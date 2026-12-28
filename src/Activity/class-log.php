<?php
/**
 * Activity log of imports and shares (story C13).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Activity;

use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Newest-last list kept in one option. Messages are plain text with no personal data:
 * callers pass titles and outcomes, never keys, emails or logins.
 */
final class Log {

	public const TYPE_IMPORT = 'import';
	public const TYPE_SHARE  = 'share';

	private const MAX_ENTRIES = 200;
	private const MAX_LENGTH  = 300;

	/**
	 * Append an entry.
	 *
	 * @param string $type    'import' or 'share'.
	 * @param string $message What happened.
	 */
	public static function add( string $type, string $message ): void {
		$entries   = self::entries();
		$entries[] = array(
			'time'    => time(),
			'type'    => self::TYPE_IMPORT === $type ? self::TYPE_IMPORT : self::TYPE_SHARE,
			'message' => mb_substr( sanitize_text_field( $message ), 0, self::MAX_LENGTH ),
		);
		update_option( Data::OPTION_ACTIVITY_LOG, array_slice( $entries, -self::MAX_ENTRIES ), false );
	}

	/**
	 * Newest entries first.
	 *
	 * @param int $limit Most entries to return.
	 * @return list<array{time: int, type: string, message: string}>
	 */
	public static function recent( int $limit = 50 ): array {
		return array_slice( array_reverse( self::entries() ), 0, max( 0, $limit ) );
	}

	/**
	 * Stored entries, oldest first. Anything that is not a well-formed entry is dropped.
	 *
	 * @return list<array{time: int, type: string, message: string}>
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
				);
			}
		}
		return $out;
	}
}
