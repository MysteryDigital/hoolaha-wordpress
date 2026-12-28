<?php
/**
 * Plugin bootstrap: the single place that wires hooks.
 *
 * @package Hoolaha
 */

namespace Hoolaha;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every component's hooks.
 */
class Plugin {

	/**
	 * Register hooks. Add new components here (REST, sync, ...).
	 */
	public function init(): void {
		if ( is_admin() ) {
			( new Admin\Settings() )->register();
		}
	}
}
