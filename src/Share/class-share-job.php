<?php
/**
 * Cron handler that sends one post to Hoolaha.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Publish_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * The only place that calls Publish_Api::submit_post.
 *
 * @phpstan-import-type Result from Share_Result
 */
class Share_Job {

	/** Seconds to wait after publishing, so the editor can save the meta box first. */
	public const PUBLISH_DELAY = 60;

	/** Minutes to wait before retry 1, 2 and 3 (E16). Then the share is marked failed. */
	private const BACKOFF = array( 1, 5, 30 );

	/** Caption override meta key. */
	public const META_CAPTION = \Hoolaha\Data::META_SHARE_CAPTION;

	/**
	 * Store dependencies.
	 *
	 * @param Publish_Api       $publish  Publish API.
	 * @param Connection_Status $status   Connection state.
	 * @param Share_Settings    $settings Defaults and per-post choices.
	 */
	public function __construct( private Publish_Api $publish, private Connection_Status $status, private Share_Settings $settings ) {}

	/** Register the cron handler. */
	public function register(): void {
		add_action( Data::CRON_SHARE, array( $this, 'run' ) );
	}

	/**
	 * Queue one single event.
	 *
	 * @param int $post_id Post ID.
	 * @param int $delay   Seconds from now.
	 */
	public static function schedule( int $post_id, int $delay ): void {
		wp_schedule_single_event( time() + $delay, Data::CRON_SHARE, array( $post_id ) );
	}

	/**
	 * Send the post.
	 *
	 * @param positive-int $post_id Post ID.
	 */
	public function run( int $post_id ): void {
		$current = Share_Result::get( $post_id );
		// A stray or duplicate event (already sent, or never queued) does nothing.
		if ( null === $current || ! in_array( $current['status'], array( Share_Result::SCHEDULED, Share_Result::RETRYING ), true ) ) {
			return;
		}
		// A retry keeps the earlier outcomes and sends the failed channels; a first send uses the post's choice.
		$failed    = array_column( array_filter( $current['channels'], static fn( array $c ): bool => 'failed' === $c['status'] ), 'platform' );
		$platforms = Share_Settings::known( array() !== $current['channels'] ? $failed : $this->settings->platforms_for_post( $post_id ) );

		if ( ! Share_On_Publish::is_shareable( $post_id ) || array() === $platforms ) {
			// Nothing reached Hoolaha: forget the placeholder so a later publication can share.
			if ( '' === $current['post_id'] && array() === $current['channels'] ) {
				Share_Result::clear( $post_id );
			}
			return;
		}

		$brand = (string) get_option( Data::OPTION_BRAND_ID, '' );
		if ( '' === $brand || ! $this->status->share_enabled() ) {
			Share_Result::put( $post_id, Share_Result::FAILED, $current['channels'], __( 'Hoolaha is not connected for sharing.', 'hoolaha' ), 0, $current['post_id'] );
			return;
		}

		$text    = $this->text( $post_id );
		$retried = false;
		while ( true ) {
			try {
				$result = $this->publish->submit_post( $post_id . ':' . Share_Result::rev( $post_id ), $brand, $text, $platforms );
			} catch ( Api_Exception $e ) {
				if ( Api_Exception::CONFLICT === $e->reason() && ! $retried ) {
					$retried = true;
					Share_Result::bump_rev( $post_id );
					continue;
				}
				$this->fail( $post_id, $e, $current );
				return;
			}
			break;
		}

		$status   = in_array( $result['status'], array( Share_Result::QUEUED, Share_Result::POSTED, Share_Result::PARTIAL, Share_Result::FAILED ), true ) ? $result['status'] : Share_Result::FAILED;
		$channels = array();
		foreach ( array_merge( $current['channels'], Share_Result::clean_channels( $result['channels'] ) ) as $c ) {
			$channels[ $c['platform'] ] = $c;
			// Later outcomes replace earlier ones for the same channel.
		}
		$channels = array_values( $channels );
		$states   = array_column( $channels, 'status' );
		if ( array() !== $current['channels'] && in_array( 'failed', $states, true ) ) {
			$status = in_array( 'posted', $states, true ) ? Share_Result::PARTIAL : Share_Result::FAILED;
		}
		Share_Result::put( $post_id, $status, $channels, '', 0, sanitize_text_field( $result['post_id'] ) );
	}

	/**
	 * Back off on a retryable error, else store the failure.
	 *
	 * @param int           $post_id Post ID.
	 * @param Api_Exception $e       Error.
	 * @phpstan-param Result $current
	 * @param array         $current Result before this call.
	 */
	private function fail( int $post_id, Api_Exception $e, array $current ): void {
		$failures = $current['attempts'] + 1;
		$channels = $current['channels'];
		$remote   = $current['post_id'];
		if ( $e->is_retryable() && $failures <= count( self::BACKOFF ) ) {
			Share_Result::put( $post_id, Share_Result::RETRYING, $channels, $e->user_message(), $failures, $remote );
			self::schedule( $post_id, self::BACKOFF[ $failures - 1 ] * MINUTE_IN_SECONDS );
			return;
		}
		if ( Api_Exception::UNAUTHORIZED === $e->reason() ) {
			$this->status->check();
			// Shows the revoked-key notice (A5).
		}
		Share_Result::put( $post_id, Share_Result::FAILED, $channels, $e->user_message(), $failures, $remote );
	}

	/**
	 * Title, excerpt and permalink only (E7). A caption replaces title and excerpt.
	 *
	 * @param int $post_id Post ID.
	 */
	private function text( int $post_id ): string {
		$caption = (string) get_post_meta( $post_id, self::META_CAPTION, true );
		$clean   = static fn( string $s ): string => trim( html_entity_decode( wp_strip_all_tags( $s ), ENT_QUOTES, 'UTF-8' ) );
		$lead    = '' !== trim( $caption ) ? trim( $caption ) : trim( $clean( get_the_title( $post_id ) ) . "\n\n" . $clean( get_the_excerpt( $post_id ) ) );
		return $lead . "\n\n" . get_permalink( $post_id );
	}
}
