<?php
/**
 * The bug report text the owner copies by hand (stories F4 to F6, F8).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Activity;

use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use Hoolaha\Data;
use Hoolaha\Import\Import_Settings;
use Hoolaha\Share\Share_Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Plain text, built from stored state with no HTTP request, and never sent anywhere. The section names
 * and labels stay English in every language, so support can compare reports.
 */
class Bug_Report {

	/**
	 * Store dependencies.
	 *
	 * @param Credentials       $credentials Key source, for the redaction pass.
	 * @param Connection_Status $status      Cached state.
	 * @param Diagnostics       $diagnostics Current findings.
	 */
	public function __construct( private Credentials $credentials, private Connection_Status $status, private Diagnostics $diagnostics ) {}

	/** The report. */
	public function build(): string {
		$yes_no = static fn( bool $on ): string => $on ? 'yes' : 'no';
		$on_off = static fn( bool $on ): string => $on ? 'on' : 'off';
		$denied = fn( string $feature, bool $enabled ): string => $enabled ? 'on' : ( 'denied' === $this->status->feature( $feature ) ? 'denied' : 'off' );
		$import = ( new Import_Settings() )->get();
		$share  = get_option( Data::OPTION_SHARE_SETTINGS, array() );
		$brand  = (string) get_option( Data::OPTION_BRAND_ID, '' );
		$now    = time();

		$lines  = array(
			'Hoolaha bug report',
			'This text was built on this site. Nothing was sent anywhere. Read it before you share it.',
			'',
			'== Versions ==',
			'Plugin: ' . ( defined( 'HOOLAHA_VERSION' ) ? HOOLAHA_VERSION : 'unknown' ),
			'WordPress: ' . get_bloginfo( 'version' ),
			'PHP: ' . PHP_VERSION,
			'Locale: ' . get_locale(),
			'Multisite: ' . $yes_no( is_multisite() ),
			'Site timezone: ' . wp_timezone_string(),
			'',
			'== Connection ==',
			'State: ' . $this->status->state(),
			'Brand ID: ' . ( '' === $brand ? '(not set)' : $brand ),
			'Import articles: ' . $denied( 'articles', $this->status->articles_enabled() ),
			'Share posts: ' . $denied( 'share', $this->status->share_enabled() ),
			'',
			'== Settings ==',
			'Automatic import: ' . $on_off( $import['auto_import'] ),
			'Share approval required: ' . $yes_no( Share_Settings::requires_approval() ),
			'Disclosure: ' . $on_off( $import['disclosure_enabled'] ),
			'Default channels: ' . count( Share_Settings::known( is_array( $share ) ? ( $share['platforms'] ?? null ) : null ) ),
			'Allowed post types: ' . count( Share_Settings::post_types() ),
			'',
			'== Schedule ==',
			'DISABLE_WP_CRON: ' . $yes_no( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
			'Now (UTC): ' . gmdate( 'Y-m-d H:i:s', $now ),
		);
		$events = Diagnostics::cron_events();
		if ( array() === $events ) {
			$lines[] = 'No Hoolaha task is scheduled.';
		}
		foreach ( array_slice( $events, 0, 20 ) as $event ) {
			$late    = $now - $event['time'];
			$lines[] = $event['hook'] . ': next ' . gmdate( 'Y-m-d H:i:s', $event['time'] ) . ' UTC, ' . ( $late > 0 ? 'late by ' . intdiv( $late, 60 ) . ' min' : 'not due yet' );
		}

		$lines[] = '';
		$lines[] = '== Active plugins ==';
		$lines   = array_merge( $lines, $this->plugin_slugs() );

		$lines[] = '';
		$lines[] = '== Problems found ==';
		$found   = $this->diagnostics->findings();
		if ( array() === $found ) {
			$lines[] = '(none)';
		}
		foreach ( $found as $finding ) {
			$lines[] = $finding['code'] . ': ' . $finding['title'];
		}

		$lines[] = '';
		$lines[] = '== Recent log ==';
		$entries = Log::recent( 50 );
		if ( array() === $entries ) {
			$lines[] = '(empty)';
		}
		foreach ( $entries as $entry ) {
			$lines[] = gmdate( 'Y-m-d\TH:i:s\Z', $entry['time'] ) . ' ' . $entry['level'] . ' ' . ( '' === $entry['code'] ? '-' : $entry['code'] ) . ' ' . $entry['message'];
		}

		return $this->redact( implode( "\n", $lines ) . "\n" );
	}

	/**
	 * Folder names of the active plugins: no versions and no paths.
	 *
	 * @return list<string>
	 */
	private function plugin_slugs(): array {
		$files = get_option( 'active_plugins', array() );
		$files = is_array( $files ) ? $files : array();
		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			$files   = array_merge( $files, is_array( $network ) ? array_keys( $network ) : array() );
		}
		$slugs = array();
		foreach ( $files as $file ) {
			if ( is_string( $file ) ) {
				$slugs[] = (string) preg_replace( '/[^A-Za-z0-9._ -]/', '', basename( explode( '/', $file )[0], '.php' ) );
			}
		}
		$slugs = array_values( array_unique( array_filter( $slugs ) ) );
		sort( $slugs );
		return array() === $slugs ? array( '(none)' ) : $slugs;
	}

	/**
	 * Defence in depth: whatever got into the text, the key, email addresses and the site address leave it.
	 *
	 * @param string $text The report.
	 */
	private function redact( string $text ): string {
		$key = $this->credentials->key();
		if ( '' !== $key ) {
			$text = (string) str_replace( $key, '[redacted-key]', $text );
		}
		$text  = (string) preg_replace( '/[^\s@<>"\']+@[^\s@<>"\']+\.[A-Za-z]{2,}/', '[redacted-email]', $text );
		$sites = array_filter( array( rtrim( home_url(), '/' ), rtrim( site_url(), '/' ) ) );
		// Whole addresses first, then the bare hosts.
		$hosts = array_filter( array_map( static fn( string $url ): string => (string) wp_parse_url( $url, PHP_URL_HOST ), $sites ) );
		$all   = array_unique( array_merge( $sites, $hosts ) );
		usort( $all, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return str_ireplace( $all, '[site]', $text );
	}
}
