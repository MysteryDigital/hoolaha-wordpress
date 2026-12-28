<?php
/**
 * Classic meta box on the post editor (also works in the block editor, no JS).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Api\Api_Exception;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Share toggle, channels, caption, share time, preview, approval and the result per channel (C3, C5, C8, C10, C12).
 */
class Share_Meta_Box {

	private const MAX_CAPTION = 1000;

	/** Value format of an HTML datetime-local field. */
	private const TIME_FORMAT = 'Y-m-d\TH:i';

	/**
	 * The admin-post action the footer form must submit (retry or approve), '' for none.
	 *
	 * @var string
	 */
	private string $footer_action = '';

	/**
	 * Post ID of that action.
	 *
	 * @var int
	 */
	private int $footer_post = 0;

	/**
	 * Store dependencies.
	 *
	 * @param Connection_Status $status   Connection state.
	 * @param Share_Settings    $settings Defaults and per-post choices.
	 */
	public function __construct( private Connection_Status $status, private Share_Settings $settings ) {}

	/** Register hooks. */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
		add_action( 'save_post', array( $this, 'save' ) );
		add_action( 'admin_footer', array( $this, 'footer' ) );
	}

	/** Add the box to every public post type the site settings share. */
	public function add(): void {
		if ( ! $this->status->share_enabled() ) {
			return;
		}
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' !== $type && in_array( $type, Share_Settings::post_types(), true ) ) {
				add_meta_box( 'hoolaha_share', __( 'Share with Hoolaha', 'hoolaha' ), array( $this, 'render' ), $type, 'side', 'default', array( '__back_compat_meta_box' => false ) );
			}
		}
	}

	/**
	 * Render the box.
	 *
	 * @param \WP_Post $post Post being edited.
	 */
	public function render( \WP_Post $post ): void {
		$id = $post->ID;
		if ( ! Share_Settings::allows( $id ) ) {
			// No fields and no nonce: saving the post must not store choices nobody could make.
			echo '<p>' . esc_html__( 'The Hoolaha settings do not share posts in the categories of this post.', 'hoolaha' ) . '</p>';
			return;
		}
		wp_nonce_field( 'hoolaha_share_meta', 'hoolaha_share_nonce' );
		$chosen = $this->settings->platforms_for_post( $id );
		// Empty when switched off or no defaults.
		$enabled = array() !== $chosen;

		try {
			$channels = $this->settings->channels();
		} catch ( Api_Exception $e ) {
			echo '<p>' . esc_html( $e->user_message() ) . '</p>';
			$channels = array();
		}

		echo '<p><label><input type="checkbox" name="hoolaha_share_enabled" value="1"' . checked( $enabled, true, false ) . ' /> ' . esc_html__( 'Share when published', 'hoolaha' ) . '</label></p>';
		if ( $channels ) {
			echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Channels', 'hoolaha' ) . '</legend>';
		}
		foreach ( $channels as $c ) {
			printf(
				'<label style="display:block"><input type="checkbox" name="hoolaha_share_platforms[]" value="%1$s"%2$s /> %3$s <span class="description">%4$s</span></label>',
				esc_attr( $c['platform'] ),
				checked( in_array( $c['platform'], $chosen, true ), true, false ),
				esc_html( Share_Settings::labels()[ $c['platform'] ] ),
				esc_html( $c['display_handle'] )
			);
		}
		if ( $channels ) {
			echo '</fieldset>';
		}
		printf(
			'<p><label for="hoolaha_share_caption">%1$s</label><textarea id="hoolaha_share_caption" name="hoolaha_share_caption" class="widefat" rows="3" maxlength="%2$d" aria-describedby="hoolaha_share_caption_help">%3$s</textarea><span class="description" id="hoolaha_share_caption_help">%4$s</span></p>',
			esc_html__( 'Caption (optional)', 'hoolaha' ),
			absint( self::MAX_CAPTION ),
			esc_textarea( (string) get_post_meta( $id, Share_Job::META_CAPTION, true ) ),
			esc_html__( 'Replaces the title and excerpt. The link is always added.', 'hoolaha' )
		);
		$this->render_share_time( $id );
		printf(
			'<p><strong>%1$s</strong></p><pre class="hoolaha-share-preview" style="white-space:pre-wrap">%2$s</pre><p class="description">%3$s</p>',
			esc_html__( 'Preview', 'hoolaha' ),
			esc_html( Share_Job::text( $id ) ),
			esc_html__( 'This is the text that is sent, as last saved. Plain text, no images.', 'hoolaha' )
		);
		$this->render_result( $id );
	}

	/**
	 * Share time field and the note about an ignored time.
	 *
	 * @param int $post_id Post ID.
	 */
	private function render_share_time( int $post_id ): void {
		$at = Share_Settings::share_at( $post_id );
		printf(
			'<p><label for="hoolaha_share_at">%1$s</label><input type="datetime-local" id="hoolaha_share_at" name="hoolaha_share_at" class="widefat" value="%2$s" min="%3$s" aria-describedby="hoolaha_share_at_help" /><span class="description" id="hoolaha_share_at_help">%4$s</span></p>',
			esc_html__( 'Share time (optional)', 'hoolaha' ),
			esc_attr( $at > 0 ? (string) wp_date( self::TIME_FORMAT, $at ) : '' ),
			esc_attr( (string) wp_date( self::TIME_FORMAT, time() ) ),
			esc_html__( 'In the time zone of this site. Leave empty to share soon after publishing.', 'hoolaha' )
		);
		if ( '1' === (string) get_post_meta( $post_id, Data::META_SHARE_AT_IGNORED, true ) ) {
			echo '<p role="alert">' . esc_html__( 'The share time must be a valid time in the future. It was ignored.', 'hoolaha' ) . '</p>';
		}
	}

	/**
	 * Show the stored result and the retry button.
	 *
	 * @param int $post_id Post ID.
	 */
	private function render_result( int $post_id ): void {
		$result = Share_Result::get( $post_id );
		if ( null === $result ) {
			return;
		}
		echo '<hr /><p role="status"><strong>' . esc_html( self::status_label( $result['status'] ) ) . '</strong></p>';
		if ( '' !== $result['message'] ) {
			echo '<p>' . esc_html( $result['message'] ) . '</p>';
		}
		echo '<ul>';
		foreach ( $result['channels'] as $c ) {
			$label = Share_Settings::labels()[ $c['platform'] ] ?? $c['platform'];
			/* translators: 1: channel name such as LinkedIn, 2: outcome such as Posted. */
			echo '<li>' . esc_html( sprintf( __( '%1$s: %2$s', 'hoolaha' ), $label, self::channel_label( $c ) ) ) . '</li>';
		}
		echo '</ul>';
		// Only a button that does something: the same tests as the handlers.
		if ( Share_Result::AWAITING_APPROVAL === $result['status'] ) {
			echo '<p>' . esc_html__( 'Anyone who can publish posts (authors, editors and administrators) can approve this share.', 'hoolaha' ) . '</p>';
			if ( Share_Approval::can_approve( $post_id, $this->status ) && current_user_can( 'publish_posts' ) ) {
				$this->button( 'hoolaha_share_approve', $post_id, __( 'Approve and share', 'hoolaha' ) );
			}
		} elseif ( Share_Retry::can_retry( $post_id, $this->status ) && current_user_can( 'publish_posts' ) ) {
			$this->button( 'hoolaha_share_retry', $post_id, Share_Result::POSTED === $result['status'] ? __( 'Share again', 'hoolaha' ) : __( 'Retry', 'hoolaha' ) );
		}
	}

	/**
	 * Print a submit button for the footer form.
	 *
	 * @param string $action  admin-post action.
	 * @param int    $post_id Post ID.
	 * @param string $label   Button text.
	 */
	private function button( string $action, int $post_id, string $label ): void {
		$this->footer_action = $action;
		$this->footer_post   = $post_id;
		// A form cannot nest inside the editor form, so the button points at the form printed in the footer.
		printf( '<button type="submit" form="hoolaha-share-action" class="button">%s</button>', esc_html( $label ) );
	}

	/** Print the retry or approve form outside the editor form. */
	public function footer(): void {
		if ( '' === $this->footer_action ) {
			return;
		}
		echo '<form id="hoolaha-share-action" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $this->footer_action ) . '" /><input type="hidden" name="post_id" value="' . esc_attr( (string) $this->footer_post ) . '" />';
		wp_nonce_field( $this->footer_action . '_' . $this->footer_post );
		echo '</form>';
	}

	/**
	 * Save the choices. Runs after the publish transition, so the job reads them later.
	 *
	 * @param positive-int $post_id Post ID.
	 */
	public function save( int $post_id ): void {
		$nonce = isset( $_POST['hoolaha_share_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['hoolaha_share_nonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'hoolaha_share_meta' )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id )
			|| ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		update_post_meta( $post_id, Data::META_SHARE_ENABLED, isset( $_POST['hoolaha_share_enabled'] ) ? '1' : '0' );

		$platforms = Share_Settings::known( isset( $_POST['hoolaha_share_platforms'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['hoolaha_share_platforms'] ) ) : null );
		if ( array() === $platforms ) {
			// No channel ticked: fall back to the site defaults.
			delete_post_meta( $post_id, Data::META_SHARE_PLATFORMS );
		} else {
			update_post_meta( $post_id, Data::META_SHARE_PLATFORMS, $platforms );
		}

		$this->save_share_time( $post_id );
		if ( Share_Result::AWAITING_APPROVAL === ( Share_Result::get( $post_id )['status'] ?? '' ) && array() === $this->settings->platforms_for_post( $post_id ) ) {
			// Nothing to approve: no channel is chosen or sharing was switched off.
			Share_Result::clear( $post_id );
		}

		$caption = isset( $_POST['hoolaha_share_caption'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['hoolaha_share_caption'] ) ) ) : '';
		if ( '' === $caption ) {
			delete_post_meta( $post_id, Share_Job::META_CAPTION );
		} else {
			update_post_meta( $post_id, Share_Job::META_CAPTION, mb_substr( $caption, 0, self::MAX_CAPTION ) );
		}
	}

	/**
	 * Store the share time when it is a valid time in the future, else drop it and remember to say so (C12).
	 *
	 * @param positive-int $post_id Post ID.
	 */
	private function save_share_time( int $post_id ): void {
		$old = Share_Settings::share_at( $post_id );
		$raw = isset( $_POST['hoolaha_share_at'] ) && is_string( $_POST['hoolaha_share_at'] ) ? sanitize_text_field( wp_unslash( $_POST['hoolaha_share_at'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in save().
		$at  = 0;
		if ( '' !== $raw ) {
			$when = date_create_immutable_from_format( self::TIME_FORMAT, $raw, wp_timezone() );
			// The round trip rejects dates PHP would roll over, such as the 31st of February.
			$at = false !== $when && $when->format( self::TIME_FORMAT ) === $raw ? $when->getTimestamp() : 0;
		}
		// The time already stored stays valid after it has passed, so saving a shared post does not warn.
		$ignored = '' !== $raw && $at <= time() && ( 0 === $at || $at !== $old );
		if ( '' === $raw || $ignored ) {
			delete_post_meta( $post_id, Data::META_SHARE_AT );
		} else {
			update_post_meta( $post_id, Data::META_SHARE_AT, $at );
		}
		if ( $ignored ) {
			update_post_meta( $post_id, Data::META_SHARE_AT_IGNORED, '1' );
		} else {
			delete_post_meta( $post_id, Data::META_SHARE_AT_IGNORED );
		}
		// The job waits for the new time, or no longer waits when the time was removed.
		if ( Share_Settings::share_at( $post_id ) !== $old && Share_Result::SCHEDULED === ( Share_Result::get( $post_id )['status'] ?? '' ) ) {
			Share_Job::schedule( $post_id, Share_Job::PUBLISH_DELAY );
		}
	}

	/**
	 * Overall status text.
	 *
	 * @param string $status Share_Result status.
	 */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			Share_Result::AWAITING_APPROVAL => __( 'Waiting for approval', 'hoolaha' ),
			Share_Result::SCHEDULED         => __( 'Waiting to share', 'hoolaha' ),
			Share_Result::RETRYING  => __( 'Retrying soon', 'hoolaha' ),
			Share_Result::QUEUED    => __( 'Queued at Hoolaha', 'hoolaha' ),
			Share_Result::POSTED    => __( 'Shared', 'hoolaha' ),
			Share_Result::PARTIAL   => __( 'Shared to some channels', 'hoolaha' ),
			default                 => __( 'Sharing failed', 'hoolaha' ),
		};
	}

	/**
	 * Outcome text for one channel. Hoolaha's own error text is never shown.
	 *
	 * @param array{status: string, platform_post_id: string|null, reason: string|null} $channel Stored outcome.
	 */
	public static function channel_label( array $channel ): string {
		if ( 'posted' === $channel['status'] ) {
			if ( null !== $channel['platform_post_id'] && '' !== $channel['platform_post_id'] ) {
				/* translators: %s: the post ID on the social network. */
				return sprintf( __( 'Posted (ID %s)', 'hoolaha' ), $channel['platform_post_id'] );
			}
			return __( 'Posted', 'hoolaha' );
		}
		if ( 'skipped' === $channel['status'] ) {
			return match ( $channel['reason'] ) {
				'plan_restricted'      => __( 'Skipped, not included in your Hoolaha plan', 'hoolaha' ),
				'platform_unsupported' => __( 'Skipped, not supported', 'hoolaha' ),
				Share_Result::CHANNEL_GONE => __( 'Skipped, channel no longer connected', 'hoolaha' ),
				default                => __( 'Skipped, channel not connected', 'hoolaha' ),
			};
		}
		return __( 'Failed', 'hoolaha' );
	}
}
