<?php
/**
 * The one exception every Hoolaha API call can throw.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Typed failure. The message is generic and safe to show (story E10).
 */
class Api_Exception extends \RuntimeException {

	/** 401: key missing, revoked, unknown, OR lacking the route's scope (Hoolaha cannot tell them apart). */
	public const UNAUTHORIZED = 'unauthorized';
	/** 403: the account is suspended. Treat as "this key may not do that". */
	public const FORBIDDEN_SCOPE = 'forbidden_scope';
	/** 404. */
	public const NOT_FOUND = 'not_found';
	/** 429 with no error code: per-IP rate limit. Retry later. */
	public const RATE_LIMITED = 'rate_limited';
	/** 429 with code publish_quota_exceeded or spend_cutoff_exceeded: do not retry soon. */
	public const QUOTA_EXCEEDED = 'quota_exceeded';
	/** 409, e.g. code idempotency_key_reuse. */
	public const CONFLICT = 'conflict';
	/** Network error, timeout, 5xx or 503 publishing_disabled. Retry with backoff. */
	public const UNREACHABLE = 'unreachable';
	/** 2xx with a body that is not the expected JSON shape. */
	public const INVALID_RESPONSE = 'invalid_response';
	/** 400 or 422: Hoolaha refused the request; see error_code() and details(). */
	public const REJECTED = 'rejected';

	/**
	 * Build a typed failure.
	 *
	 * @param string               $reason     One of the constants above.
	 * @param int                  $status     HTTP status, 0 when there was no response.
	 * @param string               $error_code Hoolaha's "code" field, e.g. channel_not_connected.
	 * @param array<string, mixed> $details    Hoolaha's "details" field, e.g. the platforms that are not connected.
	 */
	public function __construct(
		private string $reason,
		private int $status = 0,
		private string $error_code = '',
		private array $details = array()
	) {
		parent::__construct( $reason );
	}

	/**
	 * Build from an HTTP error response.
	 *
	 * @param int                  $status     HTTP status.
	 * @param string               $error_code Hoolaha's JSON "code" field, or ''.
	 * @param array<string, mixed> $details    Hoolaha's JSON "details" field.
	 */
	public static function from_response( int $status, string $error_code = '', array $details = array() ): self {
		if ( 429 === $status ) {
			$reason = '' === $error_code ? self::RATE_LIMITED : self::QUOTA_EXCEEDED;
		} else {
			$reason = match ( true ) {
				401 === $status => self::UNAUTHORIZED,
				403 === $status => self::FORBIDDEN_SCOPE,
				404 === $status => self::NOT_FOUND,
				409 === $status => self::CONFLICT,
				400 === $status, 422 === $status => self::REJECTED,
				default => self::UNREACHABLE,
			};
		}
		return new self( $reason, $status, $error_code, $details );
	}

	/** One of the reason constants. */
	public function reason(): string {
		return $this->reason;
	}

	/** HTTP status, 0 when there was none. */
	public function status(): int {
		return $this->status;
	}

	/** Hoolaha's error code, or ''. */
	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * Hoolaha's error details, e.g. the platforms that are not connected.
	 *
	 * @return array<string, mixed>
	 */
	public function details(): array {
		return $this->details;
	}

	/** True when trying again later can succeed. */
	public function is_retryable(): bool {
		return in_array( $this->reason, array( self::UNREACHABLE, self::RATE_LIMITED ), true );
	}

	/** Short text for an admin screen. Never contains the key or the raw response. */
	public function user_message(): string {
		return match ( $this->reason ) {
			self::UNAUTHORIZED     => __( 'Hoolaha did not accept the API key, or the key lacks the scope this feature needs.', 'hoolaha' ),
			self::FORBIDDEN_SCOPE  => __( 'Hoolaha does not allow this key to do that.', 'hoolaha' ),
			self::NOT_FOUND        => __( 'Hoolaha could not find that item.', 'hoolaha' ),
			self::RATE_LIMITED     => __( 'Hoolaha is receiving too many requests. Try again in a minute.', 'hoolaha' ),
			self::QUOTA_EXCEEDED   => __( 'Your Hoolaha plan limit is reached.', 'hoolaha' ),
			self::CONFLICT         => __( 'Hoolaha reports a conflict with an earlier request.', 'hoolaha' ),
			self::REJECTED         => __( 'Hoolaha rejected the request.', 'hoolaha' ),
			self::INVALID_RESPONSE => __( 'Hoolaha sent a response the plugin does not understand.', 'hoolaha' ),
			default                => __( 'Hoolaha could not be reached. Try again later.', 'hoolaha' ),
		};
	}
}
