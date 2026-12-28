<?php
/**
 * Per-post share result, stored in post meta.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes Data::META_SHARE_RESULT and the idempotency revision.
 *
 * @phpstan-type Outcome array{platform: string, status: string, platform_post_id: string|null, published_at: string|null, error_code: string|null, retryable: bool, reason: string|null}
 * @phpstan-type Result array{rev: int, post_id: string, status: string, channels: list<Outcome>, message: string, attempts: int, updated_at: int}
 */
final class Share_Result {

	public const AWAITING_APPROVAL = 'awaiting_approval';
	public const SCHEDULED         = 'scheduled';
	public const RETRYING          = 'retrying';
	public const QUEUED            = 'queued';
	public const POSTED            = 'posted';
	public const PARTIAL           = 'partial';
	public const FAILED            = 'failed';

	/** Outcome reason of a channel that was dropped before sending. */
	public const CHANNEL_GONE = 'channel_disconnected';

	private const STATUSES = array( self::AWAITING_APPROVAL, self::SCHEDULED, self::RETRYING, self::QUEUED, self::POSTED, self::PARTIAL, self::FAILED );

	/**
	 * Stored result, or null when the post was never queued for sharing.
	 *
	 * @param int $post_id Post ID.
	 * @return Result|null
	 */
	public static function get( int $post_id ): ?array {
		$raw = get_post_meta( $post_id, Data::META_SHARE_RESULT, true );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$status   = is_string( $raw['status'] ?? null ) ? $raw['status'] : '';
		$channels = is_array( $raw['channels'] ?? null ) ? array_values( array_filter( $raw['channels'], 'is_array' ) ) : array();
		// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- type hint for PHPStan.
		/** @var Result $result */
		$result = array(
			'rev'        => (int) ( is_numeric( $raw['rev'] ?? null ) ? $raw['rev'] : 1 ),
			'post_id'    => is_string( $raw['post_id'] ?? null ) ? $raw['post_id'] : '',
			'status'     => in_array( $status, self::STATUSES, true ) ? $status : self::FAILED,
			'channels'   => $channels,
			'message'    => is_string( $raw['message'] ?? null ) ? $raw['message'] : '',
			'attempts'   => (int) ( is_numeric( $raw['attempts'] ?? null ) ? $raw['attempts'] : 0 ),
			'updated_at' => (int) ( is_numeric( $raw['updated_at'] ?? null ) ? $raw['updated_at'] : 0 ),
		);
		return $result;
	}

	/**
	 * Platforms a retry sends: those that failed and those dropped because the channel was gone.
	 *
	 * @phpstan-param list<Outcome> $channels
	 * @param array $channels Stored outcomes.
	 * @return list<string>
	 */
	public static function resendable( array $channels ): array {
		$out = array();
		foreach ( $channels as $c ) {
			if ( 'failed' === $c['status'] || self::CHANNEL_GONE === ( $c['reason'] ?? null ) ) {
				$out[] = $c['platform'];
			}
		}
		return $out;
	}

	/**
	 * Whether the post was ever queued (the "first publication only" guard).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function exists( int $post_id ): bool {
		return metadata_exists( 'post', $post_id, Data::META_SHARE_RESULT );
	}

	/**
	 * Store a result for the current revision.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $status    One of the status constants.
	 * @phpstan-param list<Outcome> $channels
	 * @param array  $channels Per channel outcome.
	 * @param string $message   Translated, safe text.
	 * @param int    $attempts  Failed calls so far.
	 * @param string $remote_id Hoolaha post ID, '' when none yet.
	 */
	public static function put( int $post_id, string $status, array $channels = array(), string $message = '', int $attempts = 0, string $remote_id = '' ): void {
		update_post_meta(
			$post_id,
			Data::META_SHARE_RESULT,
			array(
				'rev'        => self::rev( $post_id ),
				'post_id'    => $remote_id,
				'status'     => $status,
				'channels'   => $channels,
				'message'    => $message,
				'attempts'   => $attempts,
				'updated_at' => time(),
			)
		);
	}

	/**
	 * Forget a result (nothing reached Hoolaha).
	 *
	 * @param positive-int $post_id Post ID.
	 */
	public static function clear( int $post_id ): void {
		delete_post_meta( $post_id, Data::META_SHARE_RESULT );
	}

	/**
	 * Current idempotency revision, 1 when never set.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function rev( int $post_id ): int {
		return max( 1, (int) get_post_meta( $post_id, Data::META_SHARE_REV, true ) );
	}

	/**
	 * Start a new revision so Hoolaha treats the next call as a new post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function bump_rev( int $post_id ): int {
		$rev = self::rev( $post_id ) + 1;
		update_post_meta( $post_id, Data::META_SHARE_REV, $rev );
		return $rev;
	}

	/**
	 * Keep only the fields we show, as plain strings. Hoolaha's error_message is dropped on purpose (E10).
	 *
	 * @param array<mixed> $raw Channel outcomes from Publish_Api.
	 * @return list<Outcome>
	 */
	public static function clean_channels( array $raw ): array {
		$out = array();
		foreach ( $raw as $c ) {
			if ( ! is_array( $c ) || ! is_string( $c['platform'] ?? null ) || ! is_string( $c['status'] ?? null ) ) {
				continue;
			}
			$out[] = array(
				'platform'         => sanitize_key( $c['platform'] ),
				'status'           => sanitize_key( $c['status'] ),
				'platform_post_id' => is_string( $c['platform_post_id'] ?? null ) ? sanitize_text_field( $c['platform_post_id'] ) : null,
				'published_at'     => is_string( $c['published_at'] ?? null ) ? sanitize_text_field( $c['published_at'] ) : null,
				'error_code'       => is_string( $c['error_code'] ?? null ) ? sanitize_key( $c['error_code'] ) : null,
				'retryable'        => ! empty( $c['retryable'] ),
				'reason'           => is_string( $c['reason'] ?? null ) ? sanitize_key( $c['reason'] ) : null,
			);
		}
		return $out;
	}
}
