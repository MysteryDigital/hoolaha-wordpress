<?php
/**
 * Removes the stored key. Saving goes through the Settings API.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Connection;

use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Disconnect (A4).
 */
class Key_Store {

	/**
	 * Store the credentials source.
	 *
	 * @param Credentials $credentials Key source.
	 */
	public function __construct( private Credentials $credentials ) {}

	/**
	 * Forget the key and the cached connection state; the brand ID stays.
	 * Refuses when the key comes from wp-config.php, which the plugin cannot change.
	 *
	 * @return bool False when the key is locked by the constant.
	 */
	public function clear(): bool {
		if ( $this->credentials->is_locked() ) {
			return false;
		}
		// delete_option skips the sanitize filter, which would keep the old key for a blank value.
		delete_option( Data::OPTION_API_KEY );
		// Recreate it not autoloaded: the next save would otherwise re-add it with autoload on (E1).
		add_option( Data::OPTION_API_KEY, '', '', false );
		delete_option( Data::OPTION_CONNECTION );
		return true;
	}
}
