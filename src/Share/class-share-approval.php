<?php
/**
 * Approve a share that waits for approval (C10).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Activity\Explain;
use Hoolaha\Activity\Log;
use Hoolaha\Connection\Connection_Status;

defined( 'ABSPATH' ) || exit;

/**
 * Admin-post action hoolaha_share_approve. The only way out of awaiting_approval.
 */
class Share_Approval {

	/**
	 * Store dependencies.
	 *
	 * @param Connection_Status $status Connection state.
	 */
	public function __construct( private Connection_Status $status ) {}

	/** Register the admin-post action. */
	public function register(): void {
		add_action( 'admin_post_hoolaha_share_approve', array( $this, 'handle' ) );
	}

	/** Verify the request, queue the share and go back to the editor. */
	public function handle(): void {
		$post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the next line, the nonce action needs the ID.
		check_admin_referer( 'hoolaha_share_approve_' . $post_id );
		if ( $post_id < 1 || ! current_user_can( 'publish_posts' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to approve this share.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}
		$this->approve( $post_id );
		wp_safe_redirect( (string) get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	/**
	 * Whether the Approve button would do anything: the one test the button and the handler share.
	 *
	 * @param int               $post_id Post ID.
	 * @param Connection_Status $status  Connection state.
	 */
	public static function can_approve( int $post_id, Connection_Status $status ): bool {
		$result = Share_Result::get( $post_id );
		return null !== $result && Share_Result::AWAITING_APPROVAL === $result['status'] && $status->share_enabled() && Share_On_Publish::is_shareable( $post_id );
	}

	/**
	 * Queue the normal job for a post that waits for approval.
	 *
	 * @param int $post_id Post ID.
	 */
	public function approve( int $post_id ): bool {
		if ( ! self::can_approve( $post_id, $this->status ) ) {
			return false;
		}
		Share_Result::put( $post_id, Share_Result::SCHEDULED );
		Share_Job::schedule( $post_id, 0 );
		Log::add( Log::TYPE_SHARE, sprintf( /* translators: %s: post title. */ __( 'Sharing "%s" was approved and will be sent shortly.', 'hoolaha' ), Explain::clip( get_the_title( $post_id ) ) ) );
		return true;
	}
}
