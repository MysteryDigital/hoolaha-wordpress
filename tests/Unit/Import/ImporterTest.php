<?php
/**
 * Tests for the importer.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Import;

require_once __DIR__ . '/wp-stubs.php';

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Data;
use Hoolaha\Import\Import_Settings;
use Hoolaha\Import\Importer;
use Hoolaha\Import\Markdown_To_Blocks;
use Hoolaha\Import\Media_Sideload;
use PHPUnit\Framework\TestCase;

final class ImporterTest extends TestCase {

	private const BRAND = '11111111-1111-4111-8111-111111111111';

	/** @var array<string, mixed> */
	private array $inserted = array();
	/** @var array<string, mixed> */
	private array $meta = array();
	/** @var list<string> Messages written to the activity log. */
	private array $logged = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->inserted = array();
		$this->meta     = array();
		$this->logged   = array();
		Functions\stubs(
			array(
				'__'                      => static fn( $v ) => $v,
				'esc_html'                => static fn( $v ) => htmlspecialchars( $v, ENT_QUOTES ),
				'esc_url'                 => static fn( $v ) => $v,
				'wp_json_encode'          => static fn( $v ) => json_encode( $v ),
				'wp_kses_post'            => static fn( $v ) => 'K[' . $v . ']',
				'sanitize_text_field'     => static fn( $v ) => trim( strip_tags( $v ) ),
				'sanitize_textarea_field' => static fn( $v ) => trim( strip_tags( $v ) ),
				'wp_slash'                => static fn( $v ) => $v,
				'wp_is_uuid'              => static fn( $v ) => 36 === strlen( $v ),
				'get_current_user_id'     => 5,
				'wp_strip_all_tags'       => static fn( $v ) => strip_tags( $v ),
				'wp_trim_words'           => static fn( $v, $n ) => implode( ' ', array_slice( (array) preg_split( '/\s+/', trim( $v ) ), 0, $n ) ),
				'is_wp_error'             => static fn( $v ) => $v instanceof \WP_Error,
			)
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( $args ) {
				$this->inserted = $args;
				return 42;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				if ( 'hoolaha_activity_log' === $name ) {
					$this->logged = array_column( $value, 'message' );
				}
				return true;
			}
		);
		Functions\when( 'add_option' )->justReturn( true );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $key ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $settings Overrides.
	 * @param array<string, mixed> $article  Overrides.
	 * @param list<int>            $existing Existing posts.
	 */
	private function importer( array $settings = array(), array $article = array(), array $existing = array(), ?Media_Sideload $sideload = null, ?Api_Exception $throw = null ): Importer {
		Functions\when( 'get_posts' )->justReturn( $existing );
		Functions\when( 'get_option' )->justReturn( $settings );

		$api       = new class( $article + array(
			'title'           => 'T <b>x</b>',
			'excerpt'         => 'ex',
			'cover_image_url' => null,
			'published_at'    => '2026-01-01T00:00:00Z',
			'markdown'        => 'Hello',
		), $throw ) implements Articles_Api {
			public int $calls = 0;
			/** @param array<string, mixed> $article */
			public function __construct( private array $article, private ?Api_Exception $throw ) {}
			public function list_articles( string $brand_id ): array {
				return array();
			}
			public function get_article( string $brand_id, string $slug ): array {
				++$this->calls;
				if ( $this->throw ) {
					throw $this->throw;
				}
				/** @var array{title: string, excerpt: string, cover_image_url: string|null, published_at: string|null, markdown: string} $a */
				$a = $this->article;
				return $a;
			}
			public function get_quota(): array {
				return array(
					'used'         => 0,
					'cap'          => 1,
					'period_start' => '',
					'period_end'   => '',
				);
			}
		};
		$this->api = $api;
		return new Importer( $api, new Import_Settings(), $sideload ?? new Media_Sideload(), new Markdown_To_Blocks() );
	}

	private ?Articles_Api $api = null;

	public function test_creates_a_draft_with_meta(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$id = $this->importer()->import( self::BRAND, 'my-slug' );

		$this->assertSame( 42, $id );
		$this->assertSame( 'draft', $this->inserted['post_status'] );
		$this->assertSame( 5, $this->inserted['post_author'] );
		$this->assertSame( 'T x', $this->inserted['post_title'] );
		$this->assertStringContainsString( '<p>Hello</p>', $this->inserted['post_content'] );
		$this->assertSame( self::BRAND, $this->meta[ Data::META_BRAND_ID ] );
		$this->assertSame( 'my-slug', $this->meta[ Data::META_ARTICLE_SLUG ] );
		$this->assertSame( '2026-01-01T00:00:00Z', $this->meta[ Data::META_PUBLISHED_AT ] );
	}

	public function test_second_import_returns_the_existing_post_and_never_fetches(): void {
		$importer = $this->importer( array(), array(), array( 17, 30 ) );
		$this->assertSame( 17, $importer->import( self::BRAND, 'my-slug' ) );
		$this->assertSame( array(), $this->inserted );
		$this->assertSame( 0, $this->api->calls );
	}

	public function test_copy_creates_a_separate_draft_even_when_publish_is_configured(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( '2025-01-01T00:00:00Z' );
		$importer = $this->importer( array( 'status' => 'publish' ), array(), array( 17 ) );
		$this->assertSame( 42, $importer->import( self::BRAND, 'my-slug', true ) );
		$this->assertSame( 'draft', $this->inserted['post_status'] );
	}

	public function test_copy_flag_is_ignored_when_the_article_is_not_newer(): void {
		Functions\when( 'get_post_meta' )->justReturn( '2026-01-01T00:00:00Z' );
		$importer = $this->importer( array(), array(), array( 17 ) );
		$this->assertSame( 17, $importer->import( self::BRAND, 'my-slug', true ) );
		$this->assertSame( array(), $this->inserted );
	}

	public function test_a_held_lock_blocks_a_second_import(): void {
		Functions\when( 'add_option' )->justReturn( false );
		$importer = $this->importer( array(), array(), array() );
		Functions\when( 'get_option' )->justReturn( time() );
		$this->assertInstanceOf( \WP_Error::class, $importer->import( self::BRAND, 'my-slug' ) );
		$this->assertSame( array(), $this->inserted );
		$this->assertSame( 0, $this->api->calls );
	}

	public function test_the_lock_is_released_after_the_import(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$deleted = '';
		Functions\when( 'delete_option' )->alias(
			function ( $name ) use ( &$deleted ) {
				$deleted = $name;
				return true;
			}
		);
		$this->importer()->import( self::BRAND, 'my-slug' );
		$this->assertSame( 'hoolaha_import_lock_' . md5( self::BRAND . ':my-slug' ), $deleted );
	}

	public function test_publish_default_is_honoured_for_a_publisher_only(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->importer( array( 'status' => 'publish' ) )->import( self::BRAND, 's' );
		$this->assertSame( 'publish', $this->inserted['post_status'] );
	}

	public function test_publish_default_falls_back_to_draft_without_the_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->importer( array( 'status' => 'publish' ) )->import( self::BRAND, 's' );
		$this->assertSame( 'draft', $this->inserted['post_status'] );
	}

	public function test_without_a_current_user_the_first_administrator_is_the_author(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\expect( 'get_users' )->once()->with( \Mockery::on( static fn( $a ) => 'administrator' === $a['role'] && 1 === $a['number'] ) )->andReturn( array( 3 ) );
		$this->importer()->import( self::BRAND, 's' );
		$this->assertSame( 3, $this->inserted['post_author'] );
	}

	public function test_defaults_are_applied(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->importer(
			array(
				'author'   => 9,
				'category' => 4,
				'tags'     => 'a, b',
			)
		)->import( self::BRAND, 's' );
		$this->assertSame( 9, $this->inserted['post_author'] );
		$this->assertSame( array( 4 ), $this->inserted['post_category'] );
		$this->assertSame( array( 'a', 'b' ), $this->inserted['tags_input'] );
	}

	public function test_content_goes_through_kses(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->importer( array(), array( 'markdown' => '<script>x</script>' ) )->import( self::BRAND, 's' );
		$this->assertMatchesRegularExpression( '/^K\[.*&lt;script&gt;.*\]$/s', $this->inserted['post_content'] );
	}

	public function test_disclosure_top_and_bottom(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$on = array(
			'disclosure_enabled' => true,
			'disclosure_text'    => 'AI <3',
		);

		$this->importer( $on + array( 'disclosure_position' => 'top' ) )->import( self::BRAND, 's' );
		$this->assertStringStartsWith( "<!-- wp:paragraph -->\n<p>AI &lt;3</p>", $this->inserted['post_content'] );

		$this->importer( $on + array( 'disclosure_position' => 'bottom' ) )->import( self::BRAND, 's' );
		$this->assertStringEndsWith( "<p>AI &lt;3</p>\n<!-- /wp:paragraph -->", $this->inserted['post_content'] );
	}

	public function test_no_disclosure_by_default(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->importer()->import( self::BRAND, 's' );
		$this->assertSame( 1, substr_count( $this->inserted['post_content'], '<!-- wp:paragraph -->' ) );
	}

	public function test_failed_cover_does_not_fail_the_import(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$sideload = $this->createMock( Media_Sideload::class );
		$sideload->expects( $this->once() )->method( 'sideload_cover' )->with( 'https://x.test/c.png', 42, 'T x' )->willReturn( new \WP_Error( 'x' ) );
		$this->assertSame( 42, $this->importer( array(), array( 'cover_image_url' => 'https://x.test/c.png' ), array(), $sideload )->import( self::BRAND, 's' ) );
	}

	public function test_no_cover_means_no_sideload(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$sideload = $this->createMock( Media_Sideload::class );
		$sideload->expects( $this->never() )->method( 'sideload_cover' );
		$this->importer( array(), array(), array(), $sideload )->import( self::BRAND, 's' );
	}

	public function test_api_error_becomes_a_wp_error_with_the_safe_message(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$result = $this->importer( array(), array(), array(), null, Api_Exception::from_response( 404 ) )->import( self::BRAND, 's' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'hoolaha_api_not_found', $result->get_error_code() );
	}

	public function test_invalid_brand_or_slug_is_refused_without_a_call(): void {
		$importer = $this->importer();
		$this->assertInstanceOf( \WP_Error::class, $importer->import( 'nope', 's' ) );
		$this->assertInstanceOf( \WP_Error::class, $importer->import( self::BRAND, '' ) );
		$this->assertSame( 0, $this->api->calls );
	}

	public function test_insert_failure_is_returned(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_insert_post' )->justReturn( new \WP_Error( 'db' ) );
		$this->assertInstanceOf( \WP_Error::class, $this->importer()->import( self::BRAND, 's' ) );
		$this->assertSame( array(), $this->meta );
	}

	public function test_draft_flag_beats_a_publish_default(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->importer( array( 'status' => 'publish' ) )->import( self::BRAND, 's', false, true );
		$this->assertSame( 'draft', $this->inserted['post_status'] );
	}

	public function test_seo_title_and_description_are_written_for_both_plugins_as_plain_text(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->importer(
			array(),
			array(
				'title'   => 'A <i>title</i>',
				'excerpt' => 'Short <script>x</script> text',
			)
		)->import( self::BRAND, 's' );
		foreach ( array( '_yoast_wpseo_title', 'rank_math_title' ) as $key ) {
			$this->assertSame( 'A title', $this->meta[ $key ] );
		}
		foreach ( array( '_yoast_wpseo_metadesc', 'rank_math_description' ) as $key ) {
			$this->assertSame( 'Short x text', $this->meta[ $key ] );
		}
	}

	public function test_seo_description_comes_from_the_body_when_there_is_no_excerpt(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->importer(
			array(),
			array(
				'excerpt'  => '',
				'markdown' => 'The body text',
			)
		)->import( self::BRAND, 's' );
		$this->assertStringContainsString( 'The body text', $this->meta['rank_math_description'] );
		$this->assertSame( $this->meta['rank_math_description'], $this->inserted['post_excerpt'] );
	}

	public function test_the_filter_switches_seo_meta_off(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Monkey\Filters\expectApplied( 'hoolaha_import_seo_meta' )->once()->andReturn( false );
		$this->importer()->import( self::BRAND, 's' );
		$this->assertArrayNotHasKey( 'rank_math_title', $this->meta );
		$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $this->meta );
		$this->assertArrayHasKey( Data::META_BRAND_ID, $this->meta );
	}

	public function test_imports_and_failures_are_logged_without_the_key_or_a_user(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->importer()->import( self::BRAND, 's' );
		$this->assertSame( array( 'Imported "T x" as draft.' ), $this->logged );

		$this->logged = array();
		$this->importer( array(), array(), array(), null, Api_Exception::from_response( 404 ) )->import( self::BRAND, 's' );
		$this->assertCount( 1, $this->logged );
		$this->assertStringContainsString( 'Importing the article "s" failed: Hoolaha no longer has that item.', $this->logged[0] );
	}

	public function test_an_existing_post_is_not_logged_again(): void {
		$this->importer( array(), array(), array( 17 ) )->import( self::BRAND, 's' );
		$this->assertSame( array(), $this->logged );
	}

	public function test_trashed_posts_count_only_when_asked(): void {
		$importer = $this->importer();
		$statuses = array();
		Functions\when( 'get_posts' )->alias(
			function ( $args ) use ( &$statuses ) {
				$statuses[] = $args['post_status'];
				return array();
			}
		);
		$importer->posts_by_slug( self::BRAND );
		$importer->posts_by_slug( self::BRAND, true );
		$this->assertNotContains( 'trash', $statuses[0] );
		$this->assertContains( 'trash', $statuses[1] );
	}
}
