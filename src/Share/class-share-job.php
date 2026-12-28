<?php
/**
 * Cron handler that sends one post to Hoolaha.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Activity\Log;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Publish_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * The only place that calls Publish_Api::submit_post.
 *
 * @phpstan-import-type Result from Share_Result
 * @phpstan-import-type Outcome from Share_Result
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
	 * Queue the one event of a post: after the delay, and not before the chosen share time (C12).
	 *
	 * @param int $post_id Post ID.
	 * @param int $delay   Seconds from now.
	 */
	public static function schedule( int $post_id, int $delay ): void {
		// Replace a waiting event, so a new share time never leaves two jobs that would post twice.
		wp_clear_scheduled_hook( Data::CRON_SHARE, array( $post_id ) );
		wp_schedule_single_event( max( time() + $delay, Share_Settings::share_at( $post_id ) ), Data::CRON_SHARE, array( $post_id ) );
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
		// Never before the chosen time, whatever woke the job.
		if ( Share_Settings::share_at( $post_id ) > time() ) {
			self::schedule( $post_id, 0 );
			return;
		}
		// A retry keeps the earlier outcomes and sends the failed channels; a first send uses the post's choice.
		$platforms = $this->settings->is_enabled( $post_id ) ? Share_Settings::known( array() !== $current['channels'] ? Share_Result::resendable( $current['channels'] ) : $this->settings->platforms_for_post( $post_id ) ) : array();

		if ( ! Share_On_Publish::is_shareable( $post_id ) || array() === $platforms ) {
			if ( '' === $current['post_id'] && array() === $current['channels'] ) {
				// Nothing reached Hoolaha: forget the placeholder so a later publication can share.
				Share_Result::clear( $post_id );
			} else {
				// A retry was queued and then the post changed: say so instead of waiting for ever.
				$this->store( $post_id, Share_Result::FAILED, $current['channels'], __( 'This post can no longer be shared.', 'hoolaha' ), 0, $current['post_id'] );
			}
			return;
		}

		$brand = (string) get_option( Data::OPTION_BRAND_ID, '' );
		if ( '' === $brand || ! $this->status->share_enabled() ) {
			$this->store( $post_id, Share_Result::FAILED, $current['channels'], __( 'Hoolaha is not connected for sharing.', 'hoolaha' ), 0, $current['post_id'] );
			return;
		}

		// A channel chosen earlier may be gone by now: send only what is connected.
		try {
			$connected = array_column( $this->settings->channels(), 'platform' );
		} catch ( Api_Exception ) {
			// An outage counts once, in the publish call below: a second failing call per run would use up the attempts and hit Hoolaha twice. Hoolaha refuses a gone channel itself.
			$connected = $platforms;
		}
		$send = array_values( array_intersect( $platforms, $connected ) );
		// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- type hint for PHPStan.
		/** @var list<Outcome> $gone */
		$gone = array();
		foreach ( array_diff( $platforms, $send ) as $platform ) {
			$gone[] = array(
				'platform'         => $platform,
				'status'           => 'skipped',
				'platform_post_id' => null,
				'published_at'     => null,
				'error_code'       => null,
				'retryable'        => false,
				'reason'           => Share_Result::CHANNEL_GONE,
			);
		}
		if ( array() === $send ) {
			$this->store( $post_id, Share_Result::FAILED, self::merge( $current['channels'], $gone ), __( 'Channel no longer connected.', 'hoolaha' ), 0, $current['post_id'] );
			return;
		}

		$text    = self::text( $post_id );
		$retried = false;
		while ( true ) {
			try {
				$result = $this->publish->submit_post( $post_id . ':' . Share_Result::rev( $post_id ), $brand, $text, $send );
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
		$channels = self::merge( $current['channels'], $gone, Share_Result::clean_channels( $result['channels'] ) );
		$states   = array_column( $channels, 'status' );
		if ( array() !== $current['channels'] && in_array( 'failed', $states, true ) ) {
			$status = in_array( 'posted', $states, true ) ? Share_Result::PARTIAL : Share_Result::FAILED;
		}
		$this->store( $post_id, $status, $channels, '', 0, sanitize_text_field( $result['post_id'] ) );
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
			$this->store( $post_id, Share_Result::RETRYING, $channels, $e->user_message(), $failures, $remote );
			self::schedule( $post_id, self::BACKOFF[ $failures - 1 ] * MINUTE_IN_SECONDS );
			return;
		}
		if ( Api_Exception::UNAUTHORIZED === $e->reason() ) {
			$this->status->check();
			// Shows the revoked-key notice (A5).
		}
		$this->store( $post_id, Share_Result::FAILED, $channels, $e->user_message(), $failures, $remote );
	}

	/**
	 * Save the result and log the attempt (C13). The log holds the post ID and the outcome, nothing else.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $status    Share_Result status.
	 * @phpstan-param list<Outcome> $channels
	 * @param array  $channels  Per channel outcome.
	 * @param string $message   Translated, safe text.
	 * @param int    $attempts  Failed calls so far.
	 * @param string $remote_id Hoolaha post ID.
	 */
	private function store( int $post_id, string $status, array $channels, string $message, int $attempts, string $remote_id ): void {
		Share_Result::put( $post_id, $status, $channels, $message, $attempts, $remote_id );
		/* translators: 1: WordPress post ID, 2: outcome such as Shared. */
		Log::add( Log::TYPE_SHARE, sprintf( __( 'Share of post %1$d: %2$s', 'hoolaha' ), $post_id, Share_Meta_Box::status_label( $status ) ) );
	}

	/**
	 * Outcomes by channel: a later list replaces an earlier outcome of the same channel.
	 *
	 * @phpstan-param list<Outcome> ...$lists
	 * @param array ...$lists Outcome lists, oldest first.
	 * @phpstan-return list<Outcome>
	 * @return array
	 */
	private static function merge( array ...$lists ): array {
		$by = array();
		foreach ( array_merge( ...$lists ) as $c ) {
			$by[ $c['platform'] ] = $c;
		}
		return array_values( $by );
	}

	/**
	 * Title, excerpt and permalink only (E7). A caption replaces title and excerpt. The editor preview shows this same text.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function text( int $post_id ): string {
		$caption = (string) get_post_meta( $post_id, self::META_CAPTION, true );
		$clean   = static fn( string $s ): string => trim( html_entity_decode( wp_strip_all_tags( $s ), ENT_QUOTES, 'UTF-8' ) );
		$lead    = '' !== trim( $caption ) ? trim( $caption ) : trim( $clean( get_the_title( $post_id ) ) . "\n\n" . $clean( get_the_excerpt( $post_id ) ) );
		return $lead . "\n\n" . get_permalink( $post_id );
	}
}
