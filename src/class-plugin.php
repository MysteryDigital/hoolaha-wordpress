<?php
/**
 * Plugin bootstrap: the single place that wires hooks.
 *
 * @package Hoolaha
 */

namespace Hoolaha;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the shared objects once and hands them to each area.
 */
class Plugin {

	/**
	 * Register hooks. Every area exposes one entry class with register().
	 */
	public function init(): void {
		$credentials = new Connection\Credentials();
		$transport   = new Api\Wp_Transport( $credentials );
		$articles    = new Api\Articles_Client( $transport );
		$publish     = new Api\Publish_Client( $transport );
		$status      = new Connection\Connection_Status( $credentials, $articles, $publish );

		if ( is_admin() ) {
			$keys = new Connection\Key_Store( $credentials );
			( new Admin\Settings( $credentials, $keys, $status, $articles ) )->register();
			( new Admin\Notices( $status ) )->register();
			( new Admin\Assets() )->register();
			( new Admin\Site_Health( $credentials, $status ) )->register();
			( new Admin\Privacy_Policy() )->register();
			$diagnostics = new Activity\Diagnostics( $credentials, $status );
			( new Activity\Log_Screen( $diagnostics, new Activity\Bug_Report( $credentials, $status, $diagnostics ) ) )->register();
			// A key set by the HOOLAHA_API_KEY constant has no cached state until the first probe.
			add_action(
				'admin_init',
				static function () use ( $credentials, $status ): void {
					if ( $credentials->has_key() && 0 === $status->checked_at() ) {
						$status->check();
					}
				}
			);
		}
		( new Import\Import_Module( $articles, $status ) )->register();
		( new Share\Share_Module( $publish, $status ) )->register();
	}
}
