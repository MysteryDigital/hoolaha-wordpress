<?php
/**
 * Tests for Diagnostics.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Activity;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Activity\Diagnostics;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use Hoolaha\Data;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class DiagnosticsTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = array();
	/** @var array<int, array<string, mixed>> */
	private array $cron = array();
	/** @var array<int, array<string, mixed>> */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array( Data::OPTION_BRAND_ID => '11111111-1111-4111-8111-111111111111' );
		$this->cron    = array();
		$this->meta    = array();
		Functions\stubs(
			array(
				'__'                  => static fn( $v ) => $v,
				'_n'                  => static fn( $one, $many, $n ) => 1 === $n ? $one : $many,
				'sanitize_text_field' => static fn( $v ) => trim( strip_tags( (string) $v ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions
				'wp_parse_url'        => static fn( $u, $c = -1 ) => parse_url( $u, $c ), // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test stub.
			)
		);
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( '_get_cron_array' )->alias( fn() => $this->cron );
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'get_posts' )->alias( fn() => array_keys( $this->meta ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param string               $state    Connection state.
	 * @param array<string,string> $features Feature results.
	 */
	private function diagnostics( bool $key = true, string $state = 'connected', array $features = array() ): Diagnostics {
		$credentials = $this->createStub( Credentials::class );
		$credentials->method( 'has_key' )->willReturn( $key );
		$status = $this->createStub( Connection_Status::class );
		$status->method( 'state' )->willReturn( $state );
		$status->method( 'feature' )->willReturnCallback( static fn( string $f ): string => $features[ $f ] ?? 'ok' );
		return new Diagnostics( $credentials, $status );
	}

	/**
	 * @return list<string>
	 */
	private function codes( Diagnostics $d ): array {
		$codes = array_column( $d->findings(), 'code' );
		foreach ( $d->findings() as $f ) {
			foreach ( array( 'code', 'level', 'title', 'cause', 'fix' ) as $field ) {
				$this->assertNotSame( '', $f[ $field ] );
			}
		}
		return $codes;
	}

	private function log( string $code, int $ago = 60, string $level = 'problem' ): void {
		$this->options[ Data::OPTION_ACTIVITY_LOG ][] = array(
			'time'    => time() - $ago,
			'type'    => 'share',
			'message' => 'm',
			'level'   => $level,
			'code'    => $code,
		);
	}

	public function test_a_healthy_site_has_no_findings(): void {
		$this->assertSame( array(), $this->diagnostics()->findings() );
	}

	public function test_without_a_key_the_one_finding_is_that_nothing_is_connected(): void {
		$this->assertSame( array( 'no_key' ), $this->codes( $this->diagnostics( false ) ) );
	}

	public function test_a_refused_key_and_an_unreachable_hoolaha(): void {
		$this->assertSame(
			array( 'unauthorized' ),
			$this->codes(
				$this->diagnostics(
					true,
					'unauthorized',
					array(
						'articles' => 'denied',
						'share'    => 'denied',
					)
				)
			)
		);
		$this->assertSame(
			array( 'unreachable' ),
			$this->codes(
				$this->diagnostics(
					true,
					'unreachable',
					array(
						'articles' => 'unknown',
						'share'    => 'unknown',
					)
				)
			)
		);
	}

	public function test_a_missing_scope_is_named_per_feature(): void {
		$this->assertSame( array( 'scope_missing_import' ), $this->codes( $this->diagnostics( true, 'connected', array( 'articles' => 'denied' ) ) ) );
		$this->assertSame( array( 'scope_missing_share' ), $this->codes( $this->diagnostics( true, 'connected', array( 'share' => 'denied' ) ) ) );
	}

	public function test_a_missing_brand_id(): void {
		$this->options[ Data::OPTION_BRAND_ID ] = '';
		$this->assertSame( array( 'brand_missing' ), $this->codes( $this->diagnostics() ) );
	}

	public function test_an_event_more_than_fifteen_minutes_late_is_overdue(): void {
		$this->cron = array( time() - 600 => array( Data::CRON_AUTO_IMPORT => array( 'a' => array() ) ) );
		$this->assertSame( array(), $this->codes( $this->diagnostics() ), 'Ten minutes late is normal for wp-cron.' );
		$this->cron = array( time() - 1000 => array( Data::CRON_SHARE => array( 'a' => array() ) ) );
		$this->assertSame( array( 'cron_overdue' ), $this->codes( $this->diagnostics() ) );
		$this->cron = array( time() + 1000 => array( Data::CRON_SHARE => array( 'a' => array() ) ) );
		$this->assertSame( array(), $this->codes( $this->diagnostics() ) );
		$this->cron = array( time() - 99999 => array( 'some_other_plugin' => array( 'a' => array() ) ) );
		$this->assertSame( array(), $this->codes( $this->diagnostics() ), 'Only the tasks of this plugin count.' );
	}

	public function test_a_share_waiting_for_more_than_two_hours_is_stuck(): void {
		$result                                   = static fn( string $status, int $age ): array => array(
			'status'     => $status,
			'updated_at' => time() - $age,
		);
		$this->meta[7][ Data::META_SHARE_RESULT ] = $result( 'scheduled', 7000 );
		$this->assertSame( array(), $this->codes( $this->diagnostics() ) );
		$this->meta[7][ Data::META_SHARE_RESULT ] = $result( 'retrying', 7300 );
		$this->assertSame( array( 'job_stuck' ), $this->codes( $this->diagnostics() ) );
		$this->meta[7][ Data::META_SHARE_RESULT ] = $result( 'failed', 99999 );
		$this->assertSame( array(), $this->codes( $this->diagnostics() ), 'A finished share is not stuck.' );
		$this->meta[7][ Data::META_SHARE_RESULT ] = $result( 'awaiting_approval', 99999 );
		$this->assertSame( array(), $this->codes( $this->diagnostics() ), 'Waiting for approval is a choice, not a fault.' );
		$this->meta[7][ Data::META_SHARE_RESULT ] = $result( 'scheduled', 7300 );
		$this->meta[7][ Data::META_SHARE_AT ]     = time() + 3600;
		$this->assertSame( array(), $this->codes( $this->diagnostics() ), 'A share set for later is not late.' );
	}

	public function test_three_problems_with_one_code_in_a_day_become_one_finding_that_names_the_pattern(): void {
		$this->log( 'cover_failed', 10, 'warning' );
		$this->log( 'cover_failed', 20, 'warning' );
		$this->assertSame( array(), $this->codes( $this->diagnostics() ), 'Two is not a pattern.' );
		$this->log( 'cover_failed', 30, 'warning' );
		$this->log( 'cover_failed', 90000, 'warning' );
		$found = $this->diagnostics()->findings();
		$this->assertSame( array( 'cover_failed' ), array_column( $found, 'code' ) );
		$this->assertStringContainsString( 'This was logged 3 times in the last 24 hours.', $found[0]['cause'] );
	}

	public function test_old_entries_and_ok_entries_and_waiting_for_approval_never_make_a_pattern(): void {
		foreach ( array( 1, 2, 3, 4 ) as $i ) {
			$this->log( 'unreachable', 90000 + $i );
			$this->log( 'unreachable', $i, 'ok' );
			$this->log( 'approval_waiting', $i, 'warning' );
		}
		$this->assertSame( array(), $this->codes( $this->diagnostics() ) );
	}

	public function test_one_used_up_limit_in_the_log_is_reported_and_a_live_cause_is_not_said_twice(): void {
		$this->log( 'share_cap_reached', 10, 'warning' );
		$this->assertSame( array( 'share_cap_reached' ), $this->codes( $this->diagnostics() ) );
		foreach ( array( 1, 2, 3 ) as $i ) {
			$this->log( 'unreachable', $i );
		}
		$codes = $this->codes( $this->diagnostics( true, 'unreachable' ) );
		$this->assertSame( 1, count( array_keys( $codes, 'unreachable', true ) ) );
		$this->assertSame( 'unreachable', $codes[0], 'Problems come before warnings.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_cron_switched_off_is_explained(): void {
		define( 'DISABLE_WP_CRON', true ); // phpcs:ignore
		$this->assertSame( array( 'cron_disabled' ), $this->codes( $this->diagnostics() ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_blocked_outbound_requests_unless_the_host_is_allowed(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore
		$this->assertSame( array( 'outbound_blocked' ), $this->codes( $this->diagnostics() ) );
		define( 'WP_ACCESSIBLE_HOSTS', 'example.org, *.hoolaha.net' ); // phpcs:ignore
		$this->assertSame( array( 'outbound_blocked' ), $this->codes( $this->diagnostics() ), 'A wildcard for subdomains does not cover the bare host.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_blocked_outbound_requests_are_fine_when_the_host_is_listed(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore
		define( 'WP_ACCESSIBLE_HOSTS', 'example.org, hoolaha.net' ); // phpcs:ignore
		$this->assertSame( array(), $this->codes( $this->diagnostics() ) );
	}
}
