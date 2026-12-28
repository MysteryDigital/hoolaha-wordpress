<?php
/**
 * Share area entry point.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Api\Publish_Api;
use Hoolaha\Connection\Connection_Status;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every Share hook.
 */
class Share_Module {

	/**
	 * Store dependencies.
	 *
	 * @param Publish_Api       $publish Publish API.
	 * @param Connection_Status $status  Connection state.
	 */
	public function __construct( private Publish_Api $publish, private Connection_Status $status ) {}

	/** Register hooks. Called on every request (publishing also happens over REST and cron). */
	public function register(): void {
		$settings = new Share_Settings( $this->publish, $this->status );
		$settings->register();
		( new Share_On_Publish( $this->status ) )->register();
		( new Share_Job( $this->publish, $this->status, $settings ) )->register();
		if ( is_admin() ) {
			( new Share_Meta_Box( $this->status, $settings ) )->register();
			( new Share_Retry( $this->status ) )->register();
			( new Share_Approval( $this->status ) )->register();
		}
	}
}
