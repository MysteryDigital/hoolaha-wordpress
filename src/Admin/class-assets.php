<?php
/**
 * The admin stylesheet, loaded only on the plugin's own screens.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues assets/admin.css on Settings > Hoolaha, Posts > Hoolaha articles and Tools > Hoolaha activity.
 */
final class Assets {

	private const HOOKS = array( 'settings_page_hoolaha', 'posts_page_hoolaha-articles', 'tools_page_hoolaha-activity' );

	/** Hook in. */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Load the stylesheet on our screens only.
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public function enqueue( string $hook ): void {
		if ( in_array( $hook, self::HOOKS, true ) ) {
			wp_enqueue_style( 'hoolaha-admin', plugins_url( 'assets/admin.css', HOOLAHA_FILE ), array(), HOOLAHA_VERSION );
		}
	}
}
