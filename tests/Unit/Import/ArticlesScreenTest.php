<?php
/**
 * Tests for the import admin-post handler.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Import;

require_once __DIR__ . '/wp-stubs.php';

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Import\Articles_Screen;
use Hoolaha\Import\Importer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArticlesScreenTest extends TestCase {

	private const BRAND = '11111111-1111-4111-8111-111111111111';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			array(
				'__'                  => static fn( $v ) => $v,
				'esc_html__'          => static fn( $v ) => $v,
				'wp_unslash'          => static fn( $v ) => $v,
				'sanitize_text_field' => static fn( $v ) => trim( strip_tags( $v ) ),
				'admin_url'           => static fn( $p ) => 'https://s.test/wp-admin/' . $p,
				'get_current_user_id' => 5,
				'is_wp_error'         => static fn( $v ) => $v instanceof \WP_Error,
				'get_option'          => self::BRAND,
				'get_edit_post_link'  => static fn( $id ) => "https://s.test/wp-admin/post.php?post=$id&action=edit",
			)
		);
		$_POST = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	/** @return array{0: Articles_Screen, 1: \PHPUnit\Framework\MockObject\MockObject, 2: \stdClass} */
	private function screen( bool $enabled = true ): array {
		$status = $this->createStub( Connection_Status::class );
		$status->method( 'articles_enabled' )->willReturn( $enabled );
		$importer = $this->createMock( Importer::class );
		$sink     = new \stdClass();
		$screen   = new class( $this->createStub( Articles_Api::class ), $status, $importer, $sink ) extends Articles_Screen {
			public function __construct( Articles_Api $a, Connection_Status $s, Importer $i, private object $sink ) {
				parent::__construct( $a, $s, $i );
			}
			protected function finish( string $url ): void {
				$this->sink->url = $url; // @phpstan-ignore property.notFound
			}
		};
		return array( $screen, $importer, $sink );
	}

	public function test_bad_nonce_stops_everything(): void {
		Functions\expect( 'check_admin_referer' )->once()->with( 'hoolaha_import_article' )->andThrow( new \RuntimeException( 'nonce' ) );
		[ $screen, $importer ] = $this->screen();
		$importer->expects( $this->never() )->method( 'import' );
		$this->expectExceptionMessage( 'nonce' );
		$screen->handle_import();
	}

	public function test_missing_capability_dies_with_403(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'denied' ) );
		[ $screen, $importer ] = $this->screen();
		$importer->expects( $this->never() )->method( 'import' );
		$this->expectExceptionMessage( 'denied' );
		$screen->handle_import();
	}

	public function test_success_redirects_to_the_edit_screen(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$_POST['slug']                = 'good-slug';
		[ $screen, $importer, $sink ] = $this->screen();
		$importer->expects( $this->once() )->method( 'import' )->with( self::BRAND, 'good-slug', false )->willReturn( 42 );
		$screen->handle_import();
		$this->assertStringContainsString( 'post=42', (string) $sink->url );
	}

	public function test_copy_flag_is_passed_on(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$_POST                 = array(
			'slug' => 's',
			'copy' => '1',
		);
		[ $screen, $importer ] = $this->screen();
		$importer->expects( $this->once() )->method( 'import' )->with( self::BRAND, 's', true )->willReturn( 43 );
		$screen->handle_import();
	}

	#[DataProvider( 'hostile' )]
	public function test_hostile_slug_never_reaches_the_importer( mixed $slug ): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'set_transient' )->once();
		$_POST['slug']                = $slug;
		[ $screen, $importer, $sink ] = $this->screen();
		$importer->expects( $this->never() )->method( 'import' );
		$screen->handle_import();
		$this->assertSame( 'https://s.test/wp-admin/edit.php?page=hoolaha-articles', (string) $sink->url );
	}

	/** @return array<string, array{0: mixed}> */
	public static function hostile(): array {
		return array(
			'traversal' => array( '../../etc/passwd' ),
			'slash'     => array( 'a/b' ),
			'query'     => array( 'a?x=1' ),
			'empty'     => array( '' ),
			'array'     => array( array( 'a' ) ),
			'missing'   => array( null ),
		);
	}

	public function test_not_connected_does_not_import(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'set_transient' )->once();
		$_POST['slug']         = 'ok';
		[ $screen, $importer ] = $this->screen( false );
		$importer->expects( $this->never() )->method( 'import' );
		$screen->handle_import();
	}

	public function test_importer_error_is_stored_and_user_returns_to_the_list(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'set_transient' )->once()->with( 'hoolaha_import_error_5', 'Nope', 60 );
		$_POST['slug']                = 'ok';
		[ $screen, $importer, $sink ] = $this->screen();
		$importer->expects( $this->once() )->method( 'import' )->willReturn( new \WP_Error( 'x', 'Nope' ) );
		$screen->handle_import();
		$this->assertStringContainsString( 'page=hoolaha-articles', (string) $sink->url );
	}

	public function test_bulk_sends_every_selected_article_through_the_importer_and_summarises(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'set_transient' )->once()->with(
			'hoolaha_import_summary_5',
			array( 'a: imported.', 'b: already imported, left as it is.', 'c: not imported. Gone' ),
			60
		);
		$_POST['slugs']               = array( 'a', 'b', 'c', 'a', '../x', array( 'z' ) );
		[ $screen, $importer, $sink ] = $this->screen();
		$importer->method( 'find_posts' )->willReturnCallback( static fn( $brand, $slug ) => 'b' === $slug ? array( 9 ) : array() );
		$importer->expects( $this->exactly( 2 ) )->method( 'import' )->willReturnCallback(
			static fn( $brand, $slug ) => 'a' === $slug ? 42 : new \WP_Error( 'hoolaha_import', 'Gone' )
		);
		$screen->handle_bulk();
		$this->assertStringContainsString( 'page=hoolaha-articles', (string) $sink->url );
	}

	public function test_bulk_needs_nonce_capability_and_a_selection(): void {
		Functions\expect( 'check_admin_referer' )->once()->with( 'hoolaha_bulk_import' )->andThrow( new \RuntimeException( 'nonce' ) );
		[ $screen, $importer ] = $this->screen();
		$importer->expects( $this->never() )->method( 'import' );
		try {
			$screen->handle_bulk();
			$this->fail( 'A bad nonce must stop the request.' );
		} catch ( \RuntimeException ) {
			$this->assertTrue( true );
		}
	}

	public function test_bulk_without_capability_dies(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'denied' ) );
		[ $screen, $importer ] = $this->screen();
		$importer->expects( $this->never() )->method( 'import' );
		$this->expectExceptionMessage( 'denied' );
		$screen->handle_bulk();
	}

	public function test_bulk_with_nothing_selected_or_not_connected_imports_nothing(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'set_transient' )->twice();
		[ $screen, $importer ] = $this->screen();
		$importer->expects( $this->never() )->method( 'import' );
		$screen->handle_bulk();
		$_POST['slugs']        = array( 'a' );
		[ $screen, $importer ] = $this->screen( false );
		$importer->expects( $this->never() )->method( 'import' );
		$screen->handle_bulk();
	}

	public function test_bulk_stops_after_a_hoolaha_failure_and_caps_the_batch(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'set_transient' )->once()->with(
			'hoolaha_import_summary_5',
			array( 'a: not imported. Down', 'Stopped here. The remaining articles were not tried.' ),
			60
		);
		$_POST['slugs']        = array( 'a', 'b' );
		[ $screen, $importer ] = $this->screen();
		$importer->method( 'find_posts' )->willReturn( array() );
		$importer->expects( $this->once() )->method( 'import' )->willReturn( new \WP_Error( 'hoolaha_api_unreachable', 'Down' ) );
		$screen->handle_bulk();

		$_POST['slugs'] = array_map( static fn( $n ) => "s$n", range( 1, 25 ) );
		Functions\expect( 'set_transient' )->once()->with(
			'hoolaha_import_summary_5',
			\Mockery::on( static fn( $lines ) => 21 === count( $lines ) && str_contains( end( $lines ), 'first 20' ) ),
			60
		);
		[ $screen, $importer ] = $this->screen();
		$importer->method( 'find_posts' )->willReturn( array() );
		$importer->expects( $this->exactly( 20 ) )->method( 'import' )->willReturn( 1 );
		$screen->handle_bulk();
	}
}
