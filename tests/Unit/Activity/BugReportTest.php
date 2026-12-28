<?php
/**
 * Tests for Bug_Report.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Activity;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Activity\Bug_Report;
use Hoolaha\Activity\Diagnostics;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use Hoolaha\Data;
use PHPUnit\Framework\TestCase;

final class BugReportTest extends TestCase {

	private const KEY = 'hk_live_SECRETKEY_0123456789';

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array(
			Data::OPTION_BRAND_ID => '11111111-1111-4111-8111-111111111111',
			'active_plugins'      => array( 'woocommerce/woocommerce.php', 'hello.php', 'wordfence/wordfence.php' ),
		);
		Functions\stubs(
			array(
				'__'                 => static fn( $v ) => $v,
				'get_bloginfo'       => static fn() => '6.9',
				'get_locale'         => static fn() => 'nl_NL',
				'is_multisite'       => static fn() => false,
				'wp_timezone_string' => static fn() => 'Europe/Amsterdam',
				'home_url'           => static fn() => 'https://shop.example.org/blog/',
				'site_url'           => static fn() => 'https://shop.example.org',
				'wp_parse_url'       => static fn( $u, $c = -1 ) => parse_url( $u, $c ), // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test stub.
				'_get_cron_array'    => static fn() => array( time() - 120 => array( Data::CRON_SHARE => array( 'x' => array( 'args' => array( 7 ) ) ) ) ),
			)
		);
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		foreach ( array( 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_mail' ) as $fn ) {
			Functions\expect( $fn )->never();
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param list<array<string, string>> $findings Findings to report.
	 */
	private function report( array $findings = array() ): string {
		$credentials = $this->createStub( Credentials::class );
		$credentials->method( 'key' )->willReturn( self::KEY );
		$status = $this->createStub( Connection_Status::class );
		$status->method( 'state' )->willReturn( 'connected' );
		$status->method( 'articles_enabled' )->willReturn( true );
		$status->method( 'share_enabled' )->willReturn( false );
		$status->method( 'feature' )->willReturn( 'denied' );
		$diagnostics = $this->createStub( Diagnostics::class );
		$diagnostics->method( 'findings' )->willReturn( $findings );
		return ( new Bug_Report( $credentials, $status, $diagnostics ) )->build();
	}

	public function test_every_section_is_there_in_a_stable_order(): void {
		$report = $this->report();
		$last   = -1;
		foreach ( array( '== Versions ==', '== Connection ==', '== Settings ==', '== Schedule ==', '== Active plugins ==', '== Problems found ==', '== Recent log ==' ) as $heading ) {
			$at = strpos( $report, $heading );
			$this->assertNotFalse( $at, $heading );
			$this->assertGreaterThan( $last, $at );
			$last = (int) $at;
		}
		$this->assertStringContainsString( 'Locale: nl_NL', $report );
		$this->assertStringContainsString( 'Multisite: no', $report );
		$this->assertStringContainsString( 'Site timezone: Europe/Amsterdam', $report );
		$this->assertStringContainsString( 'Import articles: on', $report );
		$this->assertStringContainsString( 'Share posts: denied', $report );
		$this->assertStringContainsString( 'DISABLE_WP_CRON: no', $report );
		$this->assertMatchesRegularExpression( '/hoolaha_share_post: next \d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC, late by 2 min/', $report );
		$this->assertStringContainsString( "(none)\n\n== Recent log ==", $report );
	}

	public function test_plugins_are_folder_names_only_and_problems_show_code_and_title(): void {
		$report = $this->report(
			array(
				array(
					'code'  => 'brand_missing',
					'title' => 'No brand is chosen',
				),
			)
		);
		$this->assertStringContainsString( "hello\nwoocommerce\nwordfence\n", $report );
		$this->assertStringNotContainsString( '.php', $report );
		$this->assertStringContainsString( 'brand_missing: No brand is chosen', $report );
	}

	public function test_the_log_lines_have_iso_utc_time_level_code_and_message(): void {
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array(
			array(
				'time'    => 86400,
				'type'    => 'share',
				'message' => 'Sharing "A" failed.',
				'level'   => 'problem',
				'code'    => 'unreachable',
			),
		);
		$this->assertStringContainsString( '1970-01-02T00:00:00Z problem unreachable Sharing "A" failed.', $this->report() );
	}

	public function test_key_emails_and_the_site_address_are_redacted_whatever_the_source(): void {
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array(
			array(
				'time'    => 1,
				'type'    => 'share',
				'message' => 'Imported "' . self::KEY . ' bob@mail.example.com https://shop.example.org/blog/secret-post shop.example.org"',
				'level'   => 'ok',
				'code'    => '',
			),
		);
		$this->options[ Data::OPTION_BRAND_ID ]     = 'x';
		$report                                     = $this->report();
		$this->assertStringNotContainsString( self::KEY, $report );
		$this->assertStringNotContainsString( '0123456789', $report );
		$this->assertStringNotContainsString( 'bob@', $report );
		$this->assertStringNotContainsString( 'shop.example.org', $report );
		$this->assertStringContainsString( '[redacted-key]', $report );
		$this->assertStringContainsString( '[redacted-email]', $report );
		$this->assertStringContainsString( '[site]', $report );
	}
}
