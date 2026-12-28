<?php
/**
 * Tests for the cover sideload.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Import;

require_once __DIR__ . '/wp-stubs.php';

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Import\Media_Sideload;
use PHPUnit\Framework\TestCase;

final class MediaSideloadTest extends TestCase {

	private string $tmp = '';
	/** @var list<array<mixed>> */
	private array $sideloaded     = array();
	private int|\WP_Error $result = 77;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->tmp = (string) tempnam( sys_get_temp_dir(), 'hoo' );
		Functions\stubs(
			array(
				'wp_parse_url'       => static fn( $u, $c = -1 ) => parse_url( $u, $c ),
				'is_wp_error'        => static fn( $v ) => $v instanceof \WP_Error,
				'sanitize_title'     => static fn( $v ) => strtolower( preg_replace( '/\W+/', '-', $v ) ),
				'sanitize_file_name' => static fn( $v ) => $v,
				'wp_delete_file'     => static fn( $f ) => @unlink( $f ),
			)
		);
		Functions\when( 'media_handle_sideload' )->alias(
			function ( $file, $post_id, $title ) {
				$this->sideloaded[] = array( $file, $post_id, $title );
				return $this->result;
			}
		);
		Functions\when( 'download_url' )->justReturn( $this->tmp );
	}

	protected function tearDown(): void {
		@unlink( $this->tmp );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_http_and_other_schemes_are_refused_before_any_request(): void {
		Functions\expect( 'download_url' )->never();
		foreach ( array( 'http://x.test/a.png', 'file:///etc/passwd', 'ftp://x.test/a', '//x.test/a', 'garbage' ) as $url ) {
			$this->assertInstanceOf( \WP_Error::class, ( new Media_Sideload() )->sideload_cover( $url, 1, 'T' ), $url );
		}
	}

	public function test_link_local_and_private_addresses_are_refused_before_any_request(): void {
		Functions\expect( 'download_url' )->never();
		foreach ( array( 'https://169.254.169.254/latest', 'https://10.0.0.8/a.png', 'https://127.0.0.1/a.png' ) as $url ) {
			$result = ( new Media_Sideload() )->sideload_cover( $url, 1, 'T' );
			$this->assertInstanceOf( \WP_Error::class, $result, $url );
			$this->assertSame( 'hoolaha_cover_host', $result->get_error_code(), $url );
		}
	}

	public function test_download_error_is_returned(): void {
		Functions\when( 'download_url' )->justReturn( new \WP_Error( 'blocked' ) );
		$result = ( new Media_Sideload() )->sideload_cover( 'https://x.test/a.png', 1, 'T' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'blocked', $result->get_error_code() );
	}

	public function test_non_image_is_rejected_and_deleted(): void {
		Functions\when( 'wp_get_image_mime' )->justReturn( false );
		$this->assertInstanceOf( \WP_Error::class, ( new Media_Sideload() )->sideload_cover( 'https://x.test/a.png', 1, 'T' ) );
		$this->assertFileDoesNotExist( $this->tmp );
		$this->assertSame( array(), $this->sideloaded );
	}

	public function test_unsupported_image_type_is_rejected(): void {
		Functions\when( 'wp_get_image_mime' )->justReturn( 'image/svg+xml' );
		$this->assertInstanceOf( \WP_Error::class, ( new Media_Sideload() )->sideload_cover( 'https://x.test/a.svg', 1, 'T' ) );
	}

	public function test_oversize_file_is_rejected(): void {
		Functions\when( 'wp_get_image_mime' )->justReturn( 'image/png' );
		file_put_contents( $this->tmp, str_repeat( 'a', 10 * 1024 * 1024 ) );
		$this->assertInstanceOf( \WP_Error::class, ( new Media_Sideload() )->sideload_cover( 'https://x.test/a.png', 1, 'T' ) );
	}

	public function test_success_sets_the_featured_image_with_an_extension_from_the_real_type(): void {
		Functions\when( 'wp_get_image_mime' )->justReturn( 'image/webp' );
		Functions\expect( 'set_post_thumbnail' )->once()->with( 9, 77 );
		$this->assertSame( 77, ( new Media_Sideload() )->sideload_cover( 'https://x.test/cover', 9, 'My Title' ) );
		$this->assertSame(
			array(
				array(
					array(
						'name'     => 'my-title.webp',
						'tmp_name' => $this->tmp,
					),
					9,
					'My Title',
				),
			),
			$this->sideloaded
		);
	}

	public function test_a_title_that_sanitizes_to_nothing_still_gets_a_file_name(): void {
		Functions\when( 'wp_get_image_mime' )->justReturn( 'image/png' );
		Functions\when( 'sanitize_title' )->justReturn( '' );
		Functions\when( 'set_post_thumbnail' )->justReturn( true );
		( new Media_Sideload() )->sideload_cover( 'https://x.test/cover', 9, '<?php ?>' );
		$this->assertSame( 'cover.png', $this->sideloaded[0][0]['name'] );
	}

	public function test_sideload_failure_cleans_up_and_skips_the_thumbnail(): void {
		Functions\when( 'wp_get_image_mime' )->justReturn( 'image/png' );
		$this->result = new \WP_Error( 'fail' );
		Functions\expect( 'set_post_thumbnail' )->never();
		$this->assertInstanceOf( \WP_Error::class, ( new Media_Sideload() )->sideload_cover( 'https://x.test/a.png', 1, 'T' ) );
		$this->assertFileDoesNotExist( $this->tmp );
	}
}
