<?php
/**
 * Tests for Explain.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Activity;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Activity\Explain;
use Hoolaha\Api\Api_Exception;
use PHPUnit\Framework\TestCase;

final class ExplainTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			array(
				'__'                  => static fn( $v ) => $v,
				'sanitize_text_field' => static fn( $v ) => trim( strip_tags( (string) $v ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions
			)
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_every_api_exception_reason_and_plugin_cause_is_explained(): void {
		$reasons = array_values( array_filter( ( new \ReflectionClass( Api_Exception::class ) )->getConstants(), 'is_string' ) );
		$this->assertNotEmpty( $reasons );
		$wanted = array_merge( $reasons, array( 'channel_no_longer_connected', 'cover_failed', 'share_cap_reached', 'brand_missing', 'approval_waiting', 'cron_disabled', 'cron_overdue', 'job_stuck', 'outbound_blocked' ) );
		foreach ( $wanted as $code ) {
			$this->assertContains( $code, Explain::codes(), "{$code} must be explained" );
		}
	}

	public function test_every_cause_has_every_field_in_plain_words(): void {
		foreach ( Explain::codes() as $code ) {
			$cause = Explain::get( $code );
			$this->assertSame( $code, $cause['code'] );
			$this->assertContains( $cause['level'], array( 'warning', 'problem' ), $code );
			foreach ( array( 'title', 'cause', 'fix', 'short' ) as $field ) {
				$this->assertNotSame( '', trim( $cause[ $field ] ), "{$code} {$field}" );
			}
			$this->assertNotSame( $code, $cause['title'], "{$code}: the title is not the raw code" );
			$this->assertDoesNotMatchRegularExpression( '/\d{3}|HTTP|_|exception|stack/i', $cause['title'], "{$code}: no status code, jargon or snake_case in the title" );
			$this->assertMatchesRegularExpression( '/[.!]$/', $cause['fix'], "{$code}: the fix is a full sentence" );
			$this->assertMatchesRegularExpression( '/^[a-z_]+$/', $code );
		}
	}

	public function test_an_unknown_code_gets_the_generic_explanation(): void {
		$this->assertSame( 'unknown', Explain::get( 'whatever' )['code'] );
	}

	public function test_sentence_reads_what_failed_the_cause_and_what_to_do(): void {
		$this->assertSame(
			'Sharing "My post" to LinkedIn failed: the channel was disconnected in Hoolaha. Reconnect it at hoolaha.net, then press Retry.',
			Explain::sentence( 'Sharing "My post" to LinkedIn failed', 'channel_no_longer_connected' )
		);
	}

	public function test_clip_strips_markup_decodes_entities_and_cuts_long_titles(): void {
		$this->assertSame( 'Tom & Jerry', Explain::clip( '<b>Tom &amp; Jerry</b>' ) );
		$clipped = Explain::clip( str_repeat( 'é', 200 ) );
		$this->assertSame( 60, mb_strlen( $clipped ) );
		$this->assertStringEndsWith( '…', $clipped );
	}

	public function test_level_labels_are_words(): void {
		$this->assertSame( array( 'OK', 'Warning', 'Problem' ), array( Explain::level_label( 'ok' ), Explain::level_label( 'warning' ), Explain::level_label( 'problem' ) ) );
	}
}
