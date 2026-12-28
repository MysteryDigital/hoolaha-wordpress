<?php
/**
 * What is wrong right now, from stored state only (stories F1, F3).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Activity;

use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use Hoolaha\Data;
use Hoolaha\Share\Share_Result;
use Hoolaha\Share\Share_Retry;
use Hoolaha\Share\Share_Settings;
use Hoolaha\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Makes no HTTP request: it reads the cached connection state, options, cron and the log.
 *
 * @phpstan-type Finding array{code: string, level: string, title: string, cause: string, fix: string}
 */
class Diagnostics {

	/** Seconds a cron event may be late before it counts as overdue. */
	private const OVERDUE = 900;
	/** Most shares looked at for a stuck one, newest change first. shortcut: older shares are not checked, a stuck share is recent by nature. */
	private const SHARES_CHECKED = 100;
	/** Same code this many times in a day is a pattern; a used-up quota is reported at the first one. */
	private const PATTERN = 3;

	/**
	 * Store dependencies.
	 *
	 * @param Credentials       $credentials Key source.
	 * @param Connection_Status $status      Cached state.
	 */
	public function __construct( private Credentials $credentials, private Connection_Status $status ) {}

	/**
	 * Current findings, worst first. Empty when everything is fine.
	 *
	 * @return list<Finding>
	 */
	public function findings(): array {
		if ( ! $this->credentials->has_key() ) {
			return array( $this->finding( 'no_key' ) );
		}
		$codes = array();
		$state = $this->status->state();
		if ( Connection_Status::UNAUTHORIZED === $state ) {
			$codes[] = 'unauthorized';
		} elseif ( Connection_Status::UNREACHABLE === $state ) {
			$codes[] = 'unreachable';
		} elseif ( Connection_Status::CONNECTED === $state ) {
			if ( 'denied' === $this->status->feature( 'articles' ) ) {
				$codes[] = 'scope_missing_import';
			}
			if ( 'denied' === $this->status->feature( 'share' ) ) {
				$codes[] = 'scope_missing_share';
			}
		}
		if ( '' === (string) get_option( Data::OPTION_BRAND_ID, '' ) ) {
			$codes[] = 'brand_missing';
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$codes[] = 'cron_disabled';
		}
		$late = time() - self::OVERDUE;
		if ( array() !== array_filter( self::cron_events(), static fn( array $e ): bool => $e['time'] < $late ) ) {
			$codes[] = 'cron_overdue';
		}
		if ( $this->has_stuck_share() ) {
			$codes[] = 'job_stuck';
		}
		if ( $this->outbound_blocked() ) {
			$codes[] = 'outbound_blocked';
		}

		$out = array();
		foreach ( $codes as $code ) {
			$out[ $code ] = $this->finding( $code );
		}
		foreach ( $this->patterns() as $code => $count ) {
			// A cause already found from live state is not said twice.
			$out[ $code ] ??= $this->finding( $code, $count );
		}
		$rank = array_flip( array( Explain::PROBLEM, Explain::WARNING ) );
		uasort( $out, static fn( array $a, array $b ): int => $rank[ $a['level'] ] <=> $rank[ $b['level'] ] );
		return array_values( $out );
	}

	/**
	 * Plugin cron events that are scheduled, soonest first. Used by the bug report too.
	 *
	 * @return list<array{hook: string, time: int}>
	 */
	public static function cron_events(): array {
		$out = array();
		// Core documents false for an empty schedule.
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( array( Data::CRON_SHARE, Data::CRON_AUTO_IMPORT ) as $hook ) {
				foreach ( $hooks[ $hook ] ?? array() as $unused ) {
					$out[] = array(
						'hook' => $hook,
						'time' => (int) $time,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * One finding from the table. A repeated cause says how often it was seen.
	 *
	 * @param string $code  Cause code.
	 * @param int    $count Times seen in the log in the last day, 0 for a live-state finding.
	 * @return Finding
	 */
	private function finding( string $code, int $count = 0 ): array {
		$cause = Explain::get( $code );
		return array(
			'code'  => $cause['code'],
			'level' => $cause['level'],
			'title' => $cause['title'],
			/* translators: 1: how many times, 2: the usual explanation. */
			'cause' => $count > 0 ? sprintf( _n( 'This was logged %1$d time in the last 24 hours. %2$s', 'This was logged %1$d times in the last 24 hours. %2$s', $count, 'hoolaha' ), $count, $cause['cause'] ) : $cause['cause'],
			'fix'   => $cause['fix'],
		);
	}

	/**
	 * Causes that the log shows over and over in the last day.
	 *
	 * @return array<string, int> Code => times.
	 */
	private function patterns(): array {
		$since  = time() - DAY_IN_SECONDS;
		$counts = array();
		foreach ( Log::recent( 200 ) as $entry ) {
			if ( Explain::OK !== $entry['level'] && '' !== $entry['code'] && $entry['time'] >= $since && 'approval_waiting' !== $entry['code'] ) {
				$counts[ $entry['code'] ] = ( $counts[ $entry['code'] ] ?? 0 ) + 1;
			}
		}
		$quota = array( 'quota_exceeded', 'share_cap_reached' );
		return array_filter( $counts, static fn( int $n, string $code ): bool => $n >= ( in_array( $code, $quota, true ) ? 1 : self::PATTERN ), ARRAY_FILTER_USE_BOTH );
	}

	/** Whether a share has waited longer than the retry button's own limit. */
	private function has_stuck_share(): bool {
		$ids = get_posts(
			array(
				'post_type'   => 'any',
				'post_status' => 'any',
				'numberposts' => self::SHARES_CHECKED,
				'fields'      => 'ids',
				'orderby'     => 'modified',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One bounded lookup of the shares that have a result.
					array(
						'key'     => Data::META_SHARE_RESULT,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			$result = Share_Result::get( (int) $id );
			if ( null !== $result && in_array( $result['status'], array( Share_Result::SCHEDULED, Share_Result::RETRYING ), true )
				&& time() - max( $result['updated_at'], Share_Settings::share_at( (int) $id ) ) > Share_Retry::STALE ) {
				return true;
			}
		}
		return false;
	}

	/** WP_HTTP_BLOCK_EXTERNAL on and the Hoolaha host not in WP_ACCESSIBLE_HOSTS (a "*.example.com" entry matches subdomains). */
	private function outbound_blocked(): bool {
		if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
			return false;
		}
		$host    = (string) wp_parse_url( Urls::api_base(), PHP_URL_HOST );
		$allowed = defined( 'WP_ACCESSIBLE_HOSTS' ) && is_string( WP_ACCESSIBLE_HOSTS ) ? WP_ACCESSIBLE_HOSTS : '';
		foreach ( explode( ',', $allowed ) as $pattern ) {
			$pattern = trim( $pattern );
			if ( '' !== $pattern && ( $pattern === $host || ( str_starts_with( $pattern, '*.' ) && str_ends_with( $host, substr( $pattern, 1 ) ) ) ) ) {
				return false;
			}
		}
		return true;
	}
}
