<?php
/**
 * Queues a share when a post is published for the first time.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Activity\Explain;
use Hoolaha\Activity\Log;
use Hoolaha\Connection\Connection_Status;

defined( 'ABSPATH' ) || exit;

/**
 * Never calls Hoolaha: it only schedules the cron event (C4).
 */
class Share_On_Publish {

	/**
	 * Store dependencies.
	 *
	 * @param Connection_Status $status   Connection state.
	 */
	public function __construct( private Connection_Status $status ) {}

	/** Register hooks. */
	public function register(): void {
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
	}

	/**
	 * Whether a post may leave the site: published, public type, no password (C7, E7), and allowed by the site settings (C9).
	 *
	 * @param int  $post_id          Post ID.
	 * @param bool $check_categories False at publication: the block editor saves categories after the status change, so the job and the approval test them later.
	 */
	public static function is_shareable( int $post_id, bool $check_categories = true ): bool {
		if ( 'publish' !== get_post_status( $post_id ) || '' !== (string) get_post_field( 'post_password', $post_id ) ) {
			return false;
		}
		$type = get_post_type_object( (string) get_post_type( $post_id ) );
		return null !== $type && ! empty( $type->public ) && Share_Settings::allows( $post_id, $check_categories );
	}

	/**
	 * Schedule the share on the first publication only (C6).
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function on_transition( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || wp_is_post_revision( $post->ID ) ) {
			return;
		}
		if ( ! $this->status->share_enabled() || ! self::is_shareable( $post->ID, false ) || Share_Result::exists( $post->ID ) ) {
			return;
		}
		if ( Share_Settings::requires_approval() ) {
			// No job and no request until someone approves (C10).
			Share_Result::put( $post->ID, Share_Result::AWAITING_APPROVAL );
			Log::problem( Log::TYPE_SHARE, sprintf( /* translators: %s: post title. */ __( 'Sharing "%s" is on hold', 'hoolaha' ), Explain::clip( get_the_title( $post->ID ) ) ), 'approval_waiting' );
			return;
		}
		// The meta box saves after this hook, so the job reads the channels (post choice or defaults) and clears the placeholder when there are none.
		Share_Result::put( $post->ID, Share_Result::SCHEDULED );
		Share_Job::schedule( $post->ID, Share_Job::PUBLISH_DELAY );
	}
}
