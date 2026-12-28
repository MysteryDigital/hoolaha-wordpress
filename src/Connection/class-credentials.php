<?php
/**
 * Where the API key comes from.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Connection;

use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Read side of the key. Writing and clearing it belongs to Connect (screen code).
 */
class Credentials {

	/** True when wp-config.php defines HOOLAHA_API_KEY; it is never copied into the database (E1). */
	public function is_locked(): bool {
		return defined( 'HOOLAHA_API_KEY' ) && '' !== HOOLAHA_API_KEY;
	}

	/** The key, or ''. The constant wins over the option. Never print or log it. */
	public function key(): string {
		if ( defined( 'HOOLAHA_API_KEY' ) && '' !== HOOLAHA_API_KEY ) {
			return (string) HOOLAHA_API_KEY;
		}
		return (string) get_option( Data::OPTION_API_KEY, '' );
	}

	/** True when a key exists. Nothing may call Hoolaha while this is false (E8). */
	public function has_key(): bool {
		return '' !== $this->key();
	}
}
