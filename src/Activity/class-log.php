<?php
/**
 * Activity log of imports and shares (stories C13, F2, F6, F7).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Activity;

use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Newest-last list kept in one option. Messages are plain sentences with no personal data:
 * callers pass short titles and outcomes, and add() removes anything that looks like an email or a link.
 *
 * @phpstan-type Entry array{time: int, type: string, message: string, level: string, code: string}
 */
final class Log {

	public const TYPE_IMPORT = 'import';
	public const TYPE_SHARE  = 'share';

	private const MAX_ENTRIES = 200;
	private const MAX_LENGTH  = 400;

	/**
	 * Append an entry.
	 *
	 * @param string $type    'import' or 'share'.
	 * @param string $message What happened, as a full sentence.
	 * @param string $level   ok, warning or problem.
	 * @param string $code    Cause code from Explain, '' for a plain success.
	 */
	public static function add( string $type, string $message, string $level = Explain::OK, string $code = '' ): void {
		$message   = sanitize_text_field( $message );
		$message   = (string) preg_replace( '#\bhttps?://\S+#i', '[link]', $message );
		$message   = (string) preg_replace( '/[^\s@<>"\']+@[^\s@<>"\']+\.[A-Za-z]{2,}/', '[email]', $message );
		$entries   = self::entries();
		$entries[] = array(
			'time'    => time(),
			'type'    => self::TYPE_IMPORT === $type ? self::TYPE_IMPORT : self::TYPE_SHARE,
			'message' => mb_substr( $message, 0, self::MAX_LENGTH ),
			'level'   => self::level( $level ),
			'code'    => self::code( $code ),
		);
		update_option( Data::OPTION_ACTIVITY_LOG, array_slice( $entries, -self::MAX_ENTRIES ), false );
	}

	/**
	 * Append something that went wrong, worded from Explain.
	 *
	 * @param string      $type    'import' or 'share'.
	 * @param string      $subject What failed, for example: Importing "My post" failed.
	 * @param string      $code    Cause code from Explain.
	 * @param string|null $level   Override of the cause's own level, for a failure that will be tried again.
	 */
	public static function problem( string $type, string $subject, string $code, ?string $level = null ): void {
		$cause = Explain::get( $code );
		self::add( $type, Explain::sentence( $subject, $cause['code'] ), $level ?? $cause['level'], $cause['code'] );
	}

	/** Remove every entry. Touches nothing else. */
	public static function clear(): void {
		delete_option( Data::OPTION_ACTIVITY_LOG );
	}

	/**
	 * Newest entries first.
	 *
	 * @param int $limit Most entries to return.
	 * @return list<Entry>
	 */
	public static function recent( int $limit = 50 ): array {
		return array_slice( array_reverse( self::entries() ), 0, max( 0, $limit ) );
	}

	/**
	 * A cause code: lower-case letters, digits and underscores only.
	 *
	 * @param string $code Any string.
	 */
	private static function code( string $code ): string {
		return (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $code ) );
	}

	/**
	 * One of the three levels.
	 *
	 * @param string $level Any string.
	 */
	private static function level( string $level ): string {
		return in_array( $level, array( Explain::WARNING, Explain::PROBLEM ), true ) ? $level : Explain::OK;
	}

	/**
	 * Stored entries, oldest first. Anything that is not a well-formed entry is dropped; entries from
	 * before levels existed count as ok with no code.
	 *
	 * @return list<Entry>
	 */
	private static function entries(): array {
		$stored = get_option( Data::OPTION_ACTIVITY_LOG, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['time'], $entry['type'], $entry['message'] ) && is_int( $entry['time'] ) && is_string( $entry['type'] ) && is_string( $entry['message'] ) ) {
				$out[] = array(
					'time'    => $entry['time'],
					'type'    => $entry['type'],
					'message' => $entry['message'],
					'level'   => is_string( $entry['level'] ?? null ) ? self::level( $entry['level'] ) : Explain::OK,
					'code'    => is_string( $entry['code'] ?? null ) ? self::code( $entry['code'] ) : '',
				);
			}
		}
		return $out;
	}
}
