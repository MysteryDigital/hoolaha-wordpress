<?php
/**
 * Tests for Log.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Activity;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Activity\Log;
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
		$this->assertSame( 400, mb_strlen( $message ) );
	}

	public function test_levels_and_codes_are_kept_and_old_entries_read_as_ok(): void {
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array(
			array(
				'time'    => 1,
				'type'    => 'import',
				'message' => 'Old entry',
			),
		);
		Log::add( 'share', 'Bad', 'problem', 'Cover_Failed!' );
		Log::add( 'share', 'Odd', 'catastrophe' );
		$recent = Log::recent();
		$this->assertSame( array( 'ok', 'problem', 'ok' ), array( $recent[2]['level'], $recent[1]['level'], $recent[0]['level'] ) );
		$this->assertSame( 'cover_failed', $recent[1]['code'], 'The code is cut to lower-case letters, digits and underscores.' );
		$this->assertSame( array( 'ok', '' ), array( $recent[2]['level'], $recent[2]['code'] ), 'An old entry has no level or code of its own.' );
	}

	public function test_problem_words_the_message_from_explain(): void {
		Log::problem( 'share', 'Sharing "A" failed', 'unreachable', 'warning' );
		$entry = Log::recent( 1 )[0];
		$this->assertSame( 'Sharing "A" failed: Hoolaha could not be reached. Wait a few minutes. If it keeps happening, ask your host to allow outgoing connections to hoolaha.net.', $entry['message'] );
		$this->assertSame( array( 'warning', 'unreachable' ), array( $entry['level'], $entry['code'] ) );
		Log::problem( 'share', 'x', 'unreachable' );
		$this->assertSame( 'problem', Log::recent( 1 )[0]['level'], 'Without an override the cause sets the level.' );
	}

	public function test_emails_and_links_never_stay_in_a_message(): void {
		Log::add( 'import', 'Imported "mail bob@example.org or see https://example.org/a?x=1 now"' );
		$message = Log::recent( 1 )[0]['message'];
		$this->assertStringNotContainsString( 'bob@', $message );
		$this->assertStringNotContainsString( 'https://', $message );
		$this->assertStringContainsString( '[email]', $message );
		$this->assertStringContainsString( '[link]', $message );
	}

	public function test_clear_removes_only_the_log(): void {
		$this->options['hoolaha_api_key'] = 'k';
		Log::add( 'import', 'a' );
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Log::clear();
		$this->assertSame( array(), Log::recent() );
		$this->assertSame( array( 'hoolaha_api_key' => 'k' ), $this->options );
	}

	public function test_unknown_type_is_stored_as_share_and_garbage_storage_is_ignored(): void {
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array( 'junk', array( 'time' => 'x' ) );
		Log::add( 'whatever', 'm' );
		$this->assertSame( array( 'share' ), array_column( Log::recent(), 'type' ) );
	}
}
