<?php
/**
 * Retry or re-share one post (C5, C6).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Connection\Connection_Status;
use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Admin-post action hoolaha_share_retry. The one way to share a post again.
 *
 * @phpstan-import-type Result from Share_Result
 */
class Share_Retry {

	/**
	 * Store dependencies.
	 *
	 * @param Connection_Status $status Connection state.
	 */
	public function __construct( private Connection_Status $status ) {}

	/** Register the admin-post action. */
	public function register(): void {
		add_action( 'admin_post_hoolaha_share_retry', array( $this, 'handle' ) );
	}

	/** Verify the request, queue the share and go back to the editor. */
	public function handle(): void {
		$post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the next line, the nonce action needs the ID.
		check_admin_referer( 'hoolaha_share_retry_' . $post_id );
		if ( $post_id < 1 || ! current_user_can( 'publish_posts' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to share this post.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}
		$this->retry( $post_id );
		wp_safe_redirect( (string) get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	/** Seconds after which a waiting share counts as lost: longer than the longest backoff. */
	private const STALE = 7200;

	/**
	 * Whether a stored result may be sent again. A waiting share that never ran
	 * (cron lost) is stale after a while; a result with only skipped channels has nothing to resend.
	 *
	 * @phpstan-param Result $result
	 * @param array $result Stored result.
	 */
	public static function offers_retry( array $result ): bool {
		$status = $result['status'];
		$stale  = in_array( $status, array( Share_Result::SCHEDULED, Share_Result::RETRYING ), true ) && time() - $result['updated_at'] > self::STALE;
		if ( ! $stale && ! in_array( $status, array( Share_Result::FAILED, Share_Result::PARTIAL, Share_Result::POSTED ), true ) ) {
			return false;
		}
		$failed = array_filter( $result['channels'], static fn( array $c ): bool => 'failed' === $c['status'] );
		return Share_Result::POSTED === $status || array() === $result['channels'] || array() !== $failed;
	}

	/**
	 * Queue the share: the job sends the failed channels after a failure, every channel otherwise.
	 *
	 * @param int $post_id Post ID.
	 */
	public function retry( int $post_id ): bool {
		$result = Share_Result::get( $post_id );
		// Still in flight: a second event would double post.
		if ( null === $result || ! self::offers_retry( $result ) || ! $this->status->share_enabled() || ! Share_On_Publish::is_shareable( $post_id ) ) {
			return false;
		}
		// Sharing was switched off after the first send: the job would find no channel and leave the result waiting.
		if ( '0' === (string) get_post_meta( $post_id, Data::META_SHARE_ENABLED, true ) ) {
			return false;
		}
		// A lost job can still be queued in the past; it would run next to the new one and call Hoolaha twice.
		wp_clear_scheduled_hook( Data::CRON_SHARE, array( $post_id ) );
		// A new revision gives a new key: the old one would replay the old outcome.
		Share_Result::bump_rev( $post_id );
		Share_Result::put( $post_id, Share_Result::SCHEDULED, Share_Result::POSTED === $result['status'] ? array() : $result['channels'], '', 0, $result['post_id'] );
		Share_Job::schedule( $post_id, 0 );
		return true;
	}
}
