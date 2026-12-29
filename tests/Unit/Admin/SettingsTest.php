<?php
/**
 * Tests for Settings: sanitizers and admin-post guards.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Admin\Settings;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use Hoolaha\Connection\Key_Store;
use Hoolaha\Data;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class SettingsTest extends TestCase {

	private const BRAND = '123e4567-e89b-12d3-a456-426614174000';

	private Credentials&Stub $credentials;
	private Key_Store&MockObject $keys;
	private Connection_Status&MockObject $status;
	private Articles_Api&MockObject $articles;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			array(
				'sanitize_text_field' => static fn( $v ) => $v,
				'esc_html__'          => static fn( $v ) => $v,
				'__'                  => static fn( $v ) => $v,
				'_n'                  => static fn( $one, $many, $n ) => 1 === $n ? $one : $many,
			)
		);
		Functions\when( 'wp_is_uuid' )->alias( static fn( $v ) => 1 === preg_match( '/^[0-9a-f-]{36}$/', (string) $v ) );
		$this->credentials = $this->createStub( Credentials::class );
		$this->keys        = $this->createMock( Key_Store::class );
		$this->status      = $this->createMock( Connection_Status::class );
		$this->articles    = $this->createMock( Articles_Api::class );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function settings(): Settings {
		return new Settings( $this->credentials, $this->keys, $this->status, $this->articles );
	}

	public function test_new_key_is_trimmed_and_stored(): void {
		$this->assertSame( 'abc123', $this->settings()->sanitize_key_value( '  abc123  ' ) );
	}

	#[DataProvider( 'empty_values' )]
	public function test_empty_submission_keeps_the_stored_key( mixed $submitted ): void {
		Functions\expect( 'get_option' )->once()->with( Settings::OPTION_KEY, '' )->andReturn( 'saved-key' );

		$this->assertSame( 'saved-key', $this->settings()->sanitize_key_value( $submitted ) );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function empty_values(): array {
		return array(
			'empty string' => array( '' ),
			'whitespace'   => array( '   ' ),
			'null'         => array( null ),
			'array'        => array( array( 'x' ) ),
		);
	}

	public function test_locked_key_is_never_overwritten_from_the_form(): void {
		$this->credentials->method( 'is_locked' )->willReturn( true );
		Functions\expect( 'get_option' )->once()->andReturn( '' );
		$this->assertSame( '', $this->settings()->sanitize_key_value( 'attacker-key' ) );
	}

	public function test_brand_blank_clears_it_without_a_call(): void {
		$this->articles->expects( $this->never() )->method( 'list_articles' );
		$this->assertSame( '', $this->settings()->sanitize_brand_id( '  ' ) );
	}

	public function test_bad_brand_keeps_previous_value_and_reports(): void {
		Functions\expect( 'get_option' )->once()->with( Data::OPTION_BRAND_ID, '' )->andReturn( self::BRAND );
		Functions\expect( 'add_settings_error' )->once();
		$this->articles->expects( $this->never() )->method( 'list_articles' );
		$this->assertSame( self::BRAND, $this->settings()->sanitize_brand_id( '../../x<script>' ) );
	}

	public function test_brand_without_key_is_stored_without_a_call(): void {
		$this->credentials->method( 'has_key' )->willReturn( false );
		$this->articles->expects( $this->never() )->method( 'list_articles' );
		$this->assertSame( self::BRAND, $this->settings()->sanitize_brand_id( strtoupper( self::BRAND ) ) );
	}

	public function test_brand_with_articles_reports_success_and_probes_once_per_value(): void {
		$this->credentials->method( 'has_key' )->willReturn( true );
		$this->articles->expects( $this->once() )->method( 'list_articles' )->with( self::BRAND )->willReturn( array( array( 'slug' => 's' ) ) );
		Functions\expect( 'add_settings_error' )->once()->with( 'hoolaha_settings', 'hoolaha_brand', \Mockery::type( 'string' ), 'success' );
		$settings = $this->settings();
		$this->assertSame( self::BRAND, $settings->sanitize_brand_id( self::BRAND ) );
		$this->assertSame( self::BRAND, $settings->sanitize_brand_id( self::BRAND ) ); // WordPress may call twice.
	}

	public function test_brand_with_no_articles_warns_but_is_stored(): void {
		$this->credentials->method( 'has_key' )->willReturn( true );
		$this->articles->method( 'list_articles' )->willReturn( array() );
		Functions\expect( 'add_settings_error' )->once()->with( 'hoolaha_settings', 'hoolaha_brand', \Mockery::type( 'string' ), 'warning' );
		$this->assertSame( self::BRAND, $this->settings()->sanitize_brand_id( self::BRAND ) );
	}

	public function test_brand_probe_failure_shows_the_generic_message(): void {
		$this->credentials->method( 'has_key' )->willReturn( true );
		$this->articles->method( 'list_articles' )->willThrowException( new Api_Exception( Api_Exception::UNREACHABLE ) );
		Functions\expect( 'add_settings_error' )->once()->with( 'hoolaha_settings', 'hoolaha_brand', 'Hoolaha could not be reached. Try again later.' );
		$this->assertSame( self::BRAND, $this->settings()->sanitize_brand_id( self::BRAND ) );
	}

	public function test_saved_key_triggers_a_probe(): void {
		$this->status->expects( $this->once() )->method( 'check' );
		$this->settings()->on_key_saved();
	}

	public function test_disconnect_without_capability_dies_before_touching_anything(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'died' ) );
		Functions\expect( 'check_admin_referer' )->never();
		$this->keys->expects( $this->never() )->method( 'clear' );

		$this->expectExceptionMessage( 'died' );
		$this->settings()->handle_disconnect();
	}

	public function test_disconnect_with_bad_nonce_does_not_clear(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'hoolaha_disconnect' )->andThrow( new \RuntimeException( 'bad nonce' ) );
		$this->keys->expects( $this->never() )->method( 'clear' );

		$this->expectExceptionMessage( 'bad nonce' );
		$this->settings()->handle_disconnect();
	}

	public function test_recheck_needs_its_own_nonce_and_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'hoolaha_check_connection' )->andThrow( new \RuntimeException( 'bad nonce' ) );
		$this->status->expects( $this->never() )->method( 'check' );

		$this->expectExceptionMessage( 'bad nonce' );
		$this->settings()->handle_check();
	}

	public function test_disclosure_comes_with_terms_and_privacy_links(): void {
		Functions\stubs(
			array(
				'esc_url' => static fn( $v ) => $v,
			)
		);
		$this->expectOutputRegex( '#hoolaha\.net/terms.*hoolaha\.net/privacy#s' );
		$this->settings()->render_disclosure();
	}

	public function test_key_field_never_prints_the_stored_key(): void {
		Functions\stubs(
			array(
				'esc_attr' => static fn( $v ) => $v,
				'esc_url'  => static fn( $v ) => $v,
			)
		);
		$this->credentials->method( 'has_key' )->willReturn( true );
		$this->credentials->method( 'key' )->willReturn( 'super-secret' );
		ob_start();
		$this->settings()->render_key_field();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'super-secret', $html );
		$this->assertStringContainsString( 'value=""', $html );
	}

	public function test_key_and_brand_fields_go_in_the_registered_section(): void {
		Functions\when( 'register_setting' )->justReturn();
		Functions\expect( 'add_settings_section' )->once()->with( 'hoolaha_main', '', \Mockery::any(), 'hoolaha', \Mockery::type( 'array' ) );
		// Core prints only registered sections, so a field in another one never shows.
		Functions\expect( 'add_settings_field' )->twice()->with( \Mockery::any(), \Mockery::any(), \Mockery::any(), 'hoolaha', 'hoolaha_main', \Mockery::any() );
		$this->settings()->register_settings();
		$this->addToAssertionCount( 1 );
	}

	public function test_the_key_is_registered_without_a_default(): void {
		// Core re-adds an option whose value equals its registered default; that would autoload the secret (E1).
		$registered = array();
		Functions\when( 'register_setting' )->alias(
			static function ( string $group, string $option, array $args ) use ( &$registered ): void {
				$registered[ $option ] = $args;
			}
		);
		Functions\when( 'add_settings_section' )->justReturn();
		Functions\when( 'add_settings_field' )->justReturn();
		$this->settings()->register_settings();

		$this->assertArrayHasKey( 'hoolaha_api_key', $registered );
		$this->assertArrayNotHasKey( 'default', $registered['hoolaha_api_key'] );
	}
}
