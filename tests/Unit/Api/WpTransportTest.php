<?php
/**
 * Tests for the HTTP transport.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Api;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Wp_Transport;
use Hoolaha\Connection\Credentials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WpTransportTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			array(
				'wp_json_encode'                   => static fn( $v ) => json_encode( $v ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Stands in for wp_json_encode.
				'is_wp_error'                      => static fn( $v ) => $v instanceof \WP_Error,
				'wp_remote_retrieve_response_code' => static fn( $r ) => $r['code'],
				'wp_remote_retrieve_body'          => static fn( $r ) => $r['body'],
			)
		);
		if ( ! class_exists( '\WP_Error' ) ) {
			eval( 'class WP_Error { public function get_error_code() { return "http_request_failed"; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test double for a WordPress core class.
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function transport( string $key = 'secret-key' ): Wp_Transport {
		$credentials = $this->createStub( Credentials::class );
		$credentials->method( 'key' )->willReturn( $key );
		return new Wp_Transport( $credentials );
	}

	/**
	 * @param array<string, mixed>|\WP_Error $response Response.
	 */
	private function expect_call( array|\WP_Error $response ): void {
		Functions\expect( 'wp_remote_request' )->once()->andReturn( $response );
	}

	public function test_sends_bearer_key_https_and_safe_options(): void {
		Functions\expect( 'wp_remote_request' )->once()->andReturnUsing(
			function ( string $url, array $args ) {
				$this->assertSame( 'https://hoolaha.net/api/api/publish/v1/posts', $url );
				$this->assertSame( 'Bearer secret-key', $args['headers']['Authorization'] );
				$this->assertSame( 'application/json', $args['headers']['Content-Type'] );
				$this->assertSame( 'k1', $args['headers']['Idempotency-Key'] );
				$this->assertSame( '{"a":1}', $args['body'] );
				$this->assertTrue( $args['sslverify'] );
				$this->assertTrue( $args['reject_unsafe_urls'] );
				$this->assertSame( 0, $args['redirection'] );
				$this->assertSame( 20, $args['timeout'] );
				return array(
					'code' => 201,
					'body' => '{"postId":"p"}',
				);
			}
		);

		$this->assertSame( array( 'postId' => 'p' ), $this->transport()->request( 'post', '/api/publish/v1/posts', array( 'a' => 1 ), array( 'Idempotency-Key' => 'k1' ) ) );
	}

	public function test_caller_cannot_override_authorization(): void {
		Functions\expect( 'wp_remote_request' )->once()->andReturnUsing(
			function ( string $url, array $args ) {
				$this->assertSame( 'Bearer secret-key', $args['headers']['Authorization'] );
				$this->assertSame( 15, $args['timeout'] );
				return array(
					'code' => 200,
					'body' => '{"ok":true}',
				);
			}
		);
		$this->transport()->request( 'GET', '/x', null, array( 'Authorization' => 'Bearer evil' ) );
	}

	public function test_caller_cannot_add_a_differently_cased_authorization(): void {
		Functions\expect( 'wp_remote_request' )->once()->andReturnUsing(
			function ( string $url, array $args ) {
				$this->assertSame( array( 'Authorization' => 'Bearer secret-key' ), array_intersect_key( $args['headers'], array_flip( array( 'Authorization', 'authorization', 'AUTHORIZATION' ) ) ) );
				return array(
					'code' => 200,
					'body' => '{"ok":true}',
				);
			}
		);
		$this->transport()->request( 'GET', '/x', null, array( 'authorization' => 'Bearer evil' ) );
	}

	public function test_no_key_throws_unauthorized_without_sending(): void {
		Functions\expect( 'wp_remote_request' )->never();
		$this->expectException( Api_Exception::class );
		$this->expectExceptionMessage( Api_Exception::UNAUTHORIZED );
		$this->transport( '' )->request( 'GET', '/x' );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function bad_requests(): array {
		return array(
			'path without slash' => array( 'GET', '@evil.example/x' ),
			'protocol relative'  => array( 'GET', '//evil.example/x' ),
			'absolute url'       => array( 'GET', 'https://evil.example/x' ),
			'unsupported method' => array( 'DELETE', '/x' ),
		);
	}

	#[DataProvider( 'bad_requests' )]
	public function test_refuses_to_leave_the_fixed_host( string $method, string $path ): void {
		Functions\expect( 'wp_remote_request' )->never();
		$this->expectException( Api_Exception::class );
		$this->transport()->request( $method, $path );
	}

	public function test_wp_error_is_unreachable(): void {
		$this->expect_call( new \WP_Error() );
		try {
			$this->transport()->request( 'GET', '/x' );
			$this->fail( 'Expected exception.' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( Api_Exception::UNREACHABLE, $e->reason() );
		}
	}

	public function test_error_status_maps_code_and_details_and_hides_raw_body(): void {
		$this->expect_call(
			array(
				'code' => 422,
				'body' => '{"error":"secret detail","code":"channel_not_connected","details":{"platforms":["x"]}}',
			)
		);
		try {
			$this->transport()->request( 'POST', '/x', array() );
			$this->fail( 'Expected exception.' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( Api_Exception::REJECTED, $e->reason() );
			$this->assertSame( 'channel_not_connected', $e->error_code() );
			$this->assertSame( array( 'platforms' => array( 'x' ) ), $e->details() );
			$this->assertStringNotContainsString( 'secret', $e->getMessage() );
		}
	}

	public function test_redirect_is_not_followed(): void {
		$this->expect_call(
			array(
				'code' => 302,
				'body' => '',
			)
		);
		$this->expectException( Api_Exception::class );
		$this->transport()->request( 'GET', '/x' );
	}

	#[DataProvider( 'bad_bodies' )]
	public function test_2xx_with_non_object_is_invalid_response( string $body ): void {
		$this->expect_call(
			array(
				'code' => 200,
				'body' => $body,
			)
		);
		try {
			$this->transport()->request( 'GET', '/x' );
			$this->fail( 'Expected exception.' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( Api_Exception::INVALID_RESPONSE, $e->reason() );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function bad_bodies(): array {
		return array(
			'html'   => array( '<html>' ),
			'empty'  => array( '' ),
			'list'   => array( '[1,2]' ),
			'scalar' => array( '"x"' ),
		);
	}

	public function test_garbage_error_body_still_maps_status(): void {
		$this->expect_call(
			array(
				'code' => 401,
				'body' => 'not json',
			)
		);
		try {
			$this->transport()->request( 'GET', '/x' );
			$this->fail( 'Expected exception.' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( Api_Exception::UNAUTHORIZED, $e->reason() );
		}
	}
}
