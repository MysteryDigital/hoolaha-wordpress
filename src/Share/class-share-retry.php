<?php
/**
 * Retry or re-share one post (C5, C6).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Activity\Explain;
use Hoolaha\Activity\Log;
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
	public const STALE = 7200;

	/**
	 * Whether a stored result may be sent again. A waiting share that never ran
	 * (cron lost) is stale after a while; a result with nothing failed or dropped has nothing to resend.
	 *
	 * @phpstan-param Result $result
	 * @param array $result Stored result.
	 * @param int   $due    Chosen share time, a waiting share is not lost before it.
	 */
	public static function offers_retry( array $result, int $due = 0 ): bool {
		$status = $result['status'];
		$stale  = in_array( $status, array( Share_Result::SCHEDULED, Share_Result::RETRYING ), true ) && time() - max( $result['updated_at'], $due ) > self::STALE;
		if ( ! $stale && ! in_array( $status, array( Share_Result::FAILED, Share_Result::PARTIAL, Share_Result::POSTED ), true ) ) {
			return false;
		}
		return Share_Result::POSTED === $status || array() === $result['channels'] || array() !== Share_Result::resendable( $result['channels'] );
	}

	/**
	 * Whether pressing Retry or Share again would queue anything: the one test the button and the handler share.
	 *
	 * @param int               $post_id Post ID.
	 * @param Connection_Status $status  Connection state.
	 */
	public static function can_retry( int $post_id, Connection_Status $status ): bool {
		$result = Share_Result::get( $post_id );
		// Still in flight: a second event would double post. Sharing switched off: the job would find no channel and leave the result waiting.
		return null !== $result && self::offers_retry( $result, Share_Settings::share_at( $post_id ) ) && $status->share_enabled()
			&& Share_On_Publish::is_shareable( $post_id ) && '0' !== (string) get_post_meta( $post_id, Data::META_SHARE_ENABLED, true );
	}

	/**
	 * Queue the share: the job sends the failed channels after a failure, every channel otherwise.
	 *
	 * @param int $post_id Post ID.
	 */
	public function retry( int $post_id ): bool {
		$result = Share_Result::get( $post_id );
		if ( null === $result || ! self::can_retry( $post_id, $this->status ) ) {
			return false;
		}
		// A new revision gives a new key: the old one would replay the old outcome.
		Share_Result::bump_rev( $post_id );
		Share_Result::put( $post_id, Share_Result::SCHEDULED, Share_Result::POSTED === $result['status'] ? array() : $result['channels'], '', 0, $result['post_id'] );
		// Replaces a lost job that is still queued in the past: it would run next to this one and call Hoolaha twice.
		Share_Job::schedule( $post_id, 0 );
		Log::add( Log::TYPE_SHARE, sprintf( /* translators: %s: post title. */ __( 'Sharing "%s" will be tried again shortly.', 'hoolaha' ), Explain::clip( get_the_title( $post_id ) ) ) );
		return true;
	}
}
