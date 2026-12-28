<?php
/**
 * Tests for Site_Health and Privacy_Policy.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Admin\Privacy_Policy;
use Hoolaha\Admin\Site_Health;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use PHPUnit\Framework\TestCase;

final class SiteHealthTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			array(
				'__'           => static fn( $v ) => $v,
				'esc_html__'   => static fn( $v ) => $v,
				'esc_html'     => static fn( $v ) => $v,
				'esc_url'      => static fn( $v ) => $v,
				'get_option'   => static fn() => 'brand-1',
				'wp_parse_url' => static fn( $u, $c = -1 ) => parse_url( $u, $c ), // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test stub.
			)
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function section( string $key ): array {
		$credentials = $this->createStub( Credentials::class );
		$credentials->method( 'key' )->willReturn( $key );
		$status = $this->createStub( Connection_Status::class );
		$status->method( 'state' )->willReturn( 'connected' );
		$status->method( 'articles_enabled' )->willReturn( true );
		$status->method( 'share_enabled' )->willReturn( false );
		$info = ( new Site_Health( $credentials, $status ) )->add_section( array( 'wp-core' => array() ) );
		$this->assertArrayHasKey( 'wp-core', $info );
		return $info['hoolaha'];
	}

	public function test_shows_state_brand_features_and_host(): void {
		$fields = $this->section( 'hk_live_abcdefghijklmnop' )['fields'];
		$this->assertSame( 'connected', $fields['state']['value'] );
		$this->assertSame( 'brand-1', $fields['brand']['value'] );
		$this->assertSame( 'Yes', $fields['import']['value'] );
		$this->assertSame( 'No', $fields['share']['value'] );
		$this->assertSame( 'hoolaha.net', $fields['host']['value'] );
	}

	public function test_key_is_masked_to_four_characters_and_private(): void {
		$key   = 'hk_live_abcdefghijklmnop';
		$field = $this->section( $key )['fields']['api_key'];
		$this->assertTrue( $field['private'] );
		$this->assertSame( '****mnop', $field['value'] );
		$this->assertStringNotContainsString( 'hk_live', (string) json_encode( $this->section( $key ) ) );
	}

	public function test_short_key_shows_no_characters_and_missing_key_says_so(): void {
		$this->assertSame( '****', $this->section( 'abcd1234' )['fields']['api_key']['value'] );
		$this->assertSame( 'Not set', $this->section( '' )['fields']['api_key']['value'] );
	}

	public function test_privacy_text_names_host_and_what_is_sent(): void {
		$captured = array();
		Functions\expect( 'wp_add_privacy_policy_content' )->once()->andReturnUsing(
			function ( $name, $text ) use ( &$captured ) {
				$captured = array( $name, $text );
			}
		);
		( new Privacy_Policy() )->add_content();
		$this->assertSame( 'Hoolaha', $captured[0] );
		foreach ( array( 'hoolaha.net', 'title', 'excerpt', 'link', 'API key', 'Nothing is sent to Hoolaha until' ) as $needle ) {
			$this->assertStringContainsString( $needle, $captured[1] );
		}
	}
}
