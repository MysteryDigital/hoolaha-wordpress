<?php
/**
 * Cached connection state shared by all areas.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Connection;

use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Stored in option Data::OPTION_CONNECTION as
 * array{state: string, articles: string, share: string, checked_at: int}
 * where articles and share are 'ok', 'denied' or 'unknown'.
 * The read methods never call the network.
 */
class Connection_Status {

	public const NONE         = 'none';
	public const CONNECTED    = 'connected';
	public const UNAUTHORIZED = 'unauthorized';
	public const UNREACHABLE  = 'unreachable';

	/**
	 * Store dependencies.
	 *
	 * @param Credentials               $credentials Key source.
	 * @param \Hoolaha\Api\Articles_Api $articles    Articles API.
	 * @param \Hoolaha\Api\Publish_Api  $publish     Publish API.
	 */
	public function __construct(
		private Credentials $credentials,
		private \Hoolaha\Api\Articles_Api $articles,
		private \Hoolaha\Api\Publish_Api $publish
	) {}

	/** One of the state constants. Never calls the network. */
	public function state(): string {
		if ( ! $this->credentials->has_key() ) {
			return self::NONE;
		}
		return $this->field( 'state', self::NONE );
	}

	/** True when the key was accepted for the article factory. */
	public function articles_enabled(): bool {
		return 'ok' === $this->field( 'articles', 'unknown' ) && self::NONE !== $this->state();
	}

	/** True unless the publish scope was refused: a failed probe (outage) must not switch sharing off (C4). */
	public function share_enabled(): bool {
		return 'denied' !== $this->field( 'share', 'unknown' ) && self::NONE !== $this->state();
	}

	/**
	 * Per-feature result: 'ok', 'denied' or 'unknown'. Never calls the network.
	 *
	 * @param string $feature 'articles' or 'share'.
	 */
	public function feature( string $feature ): string {
		return self::NONE === $this->state() ? 'unknown' : $this->field( $feature, 'unknown' );
	}

	/** Unix time of the last probe, 0 when never. */
	public function checked_at(): int {
		$stored = get_option( Data::OPTION_CONNECTION, array() );
		return is_array( $stored ) && isset( $stored['checked_at'] ) && is_int( $stored['checked_at'] ) ? $stored['checked_at'] : 0;
	}

	/**
	 * Probe Hoolaha (one cheap call per scope: get_quota and list_channels),
	 * store the result and return the state. 401 on one scope and 200 on the
	 * other means the key is valid but lacks a scope; 401 on both means invalid.
	 */
	public function check(): string {
		if ( ! $this->credentials->has_key() ) {
			delete_option( Data::OPTION_CONNECTION );
			return self::NONE;
		}
		$articles = $this->probe( fn() => $this->articles->get_quota() );
		$share    = $this->probe( fn() => $this->publish->list_channels() );

		$state = match ( true ) {
			'ok' === $articles || 'ok' === $share => self::CONNECTED,
			'denied' === $articles && 'denied' === $share => self::UNAUTHORIZED,
			default => self::UNREACHABLE,
		};
		update_option(
			Data::OPTION_CONNECTION,
			array(
				'state'      => $state,
				'articles'   => $articles,
				'share'      => $share,
				'checked_at' => time(),
			),
			false
		);
		return $state;
	}

	/**
	 * Run one probe call.
	 *
	 * @param callable $call The API call.
	 * @return string 'ok', 'denied' or 'unknown'.
	 */
	private function probe( callable $call ): string {
		try {
			$call();
			return 'ok';
		} catch ( \Hoolaha\Api\Api_Exception $e ) {
			return in_array( $e->reason(), array( \Hoolaha\Api\Api_Exception::UNAUTHORIZED, \Hoolaha\Api\Api_Exception::FORBIDDEN_SCOPE ), true ) ? 'denied' : 'unknown';
		}
	}

	/**
	 * Read one field of the stored array.
	 *
	 * @param string $name     Field.
	 * @param string $fallback Value when missing.
	 */
	private function field( string $name, string $fallback ): string {
		$stored = get_option( Data::OPTION_CONNECTION, array() );
		return is_array( $stored ) && isset( $stored[ $name ] ) && is_string( $stored[ $name ] ) ? $stored[ $name ] : $fallback;
	}
}
