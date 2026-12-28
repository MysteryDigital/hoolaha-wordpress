<?php
/**
 * Tests for Log and Log_Screen.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Activity;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Activity\Log;
use Hoolaha\Activity\Log_Screen;
use Hoolaha\Data;
use PHPUnit\Framework\TestCase;

final class LogTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array();
		Functions\stubs(
			array(
				'sanitize_text_field' => static fn( $v ) => trim( (string) preg_replace( '/<[^>]*>/', '', (string) $v ) ),
				'esc_html'            => static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ),
				'esc_html__'          => static fn( $v ) => $v,
				'__'                  => static fn( $v ) => $v,
				'wp_date'             => static fn( $f, $t ) => 'T' . $t,
			)
		);
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				$this->options[ $name ] = $value;
				$this->assertFalse( $autoload, 'The log must not be autoloaded.' );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_recent_returns_newest_first_with_type_and_time(): void {
		Log::add( 'import', 'Imported "A"' );
		Log::add( 'share', 'Shared "B"' );
		$recent = Log::recent();
		$this->assertSame( array( 'share', 'import' ), array_column( $recent, 'type' ) );
		$this->assertSame( 'Imported "A"', $recent[1]['message'] );
		$this->assertGreaterThan( 0, $recent[0]['time'] );
	}

	public function test_keeps_only_the_last_200_entries(): void {
		for ( $i = 1; $i <= 205; $i++ ) {
			Log::add( 'share', "n{$i}" );
		}
		$this->assertCount( 200, $this->options[ Data::OPTION_ACTIVITY_LOG ] );
		$this->assertSame( 'n205', Log::recent( 1 )[0]['message'] );
		$this->assertSame( 'n6', Log::recent( 500 )[199]['message'] );
	}

	public function test_limit_applies(): void {
		Log::add( 'import', 'a' );
		Log::add( 'import', 'b' );
		$this->assertCount( 1, Log::recent( 1 ) );
		$this->assertSame( array(), Log::recent( 0 ) );
	}

	public function test_message_is_sanitized_and_capped(): void {
		Log::add( 'import', '<b>bold</b>' . str_repeat( 'x', 1000 ) );
		$message = Log::recent( 1 )[0]['message'];
		$this->assertStringNotContainsString( '<', $message );
		$this->assertSame( 300, mb_strlen( $message ) );
	}

	public function test_unknown_type_is_stored_as_share_and_garbage_storage_is_ignored(): void {
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array( 'junk', array( 'time' => 'x' ) );
		Log::add( 'whatever', 'm' );
		$this->assertSame( array( 'share' ), array_column( Log::recent(), 'type' ) );
	}

	public function test_screen_empty_state_and_escaping(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		ob_start();
		( new Log_Screen() )->render();
		$this->assertStringContainsString( 'Nothing has been imported or shared yet', (string) ob_get_clean() );

		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array(
			array(
				'time'    => 5,
				'type'    => 'import',
				'message' => '<script>alert(1)</script>',
			),
		);
		Functions\when( 'get_option' )->alias( fn( $name ) => $this->options[ $name ] ?? 'Y' );
		ob_start();
		( new Log_Screen() )->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringContainsString( '<th scope="col">', $html );
	}

	public function test_screen_refuses_without_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'denied' ) );
		$this->expectExceptionMessage( 'denied' );
		( new Log_Screen() )->render();
	}
}
