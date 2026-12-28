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
 * Share toggle, channels, caption and the result per channel (C3, C5).
 */
class Share_Meta_Box {

	private const MAX_CAPTION = 1000;

	/**
	 * Post ID that needs the retry form in the footer, 0 for none.
	 *
	 * @var int
	 */
	private int $retry_for = 0;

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

	/** Add the box to every public post type. */
	public function add(): void {
		if ( ! $this->status->share_enabled() ) {
			return;
		}
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' !== $type ) {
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
		wp_nonce_field( 'hoolaha_share_meta', 'hoolaha_share_nonce' );
		$id     = $post->ID;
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
		foreach ( $channels as $c ) {
			printf(
				'<label style="display:block"><input type="checkbox" name="hoolaha_share_platforms[]" value="%1$s"%2$s /> %3$s <span class="description">%4$s</span></label>',
				esc_attr( $c['platform'] ),
				checked( in_array( $c['platform'], $chosen, true ), true, false ),
				esc_html( Share_Settings::labels()[ $c['platform'] ] ),
				esc_html( $c['display_handle'] )
			);
		}
		printf(
			'<p><label for="hoolaha_share_caption">%1$s</label><textarea id="hoolaha_share_caption" name="hoolaha_share_caption" class="widefat" rows="3" maxlength="%2$d">%3$s</textarea><span class="description">%4$s</span></p>',
			esc_html__( 'Caption (optional)', 'hoolaha' ),
			absint( self::MAX_CAPTION ),
			esc_textarea( (string) get_post_meta( $id, Share_Job::META_CAPTION, true ) ),
			esc_html__( 'Replaces the title and excerpt. The link is always added.', 'hoolaha' )
		);
		$this->render_result( $id );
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
		echo '<hr /><p><strong>' . esc_html( self::status_label( $result['status'] ) ) . '</strong></p>';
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
		if ( Share_Retry::offers_retry( $result ) && current_user_can( 'publish_posts' ) ) {
			$this->retry_for = $post_id;
			// A form cannot nest inside the editor form, so the button points at the form printed in the footer.
			printf(
				'<button type="submit" form="hoolaha-share-retry" class="button">%s</button>',
				esc_html( Share_Result::POSTED === $result['status'] ? __( 'Share again', 'hoolaha' ) : __( 'Retry', 'hoolaha' ) )
			);
		}
	}

	/** Print the retry form outside the editor form. */
	public function footer(): void {
		if ( $this->retry_for < 1 ) {
			return;
		}
		echo '<form id="hoolaha-share-retry" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="hoolaha_share_retry" /><input type="hidden" name="post_id" value="' . esc_attr( (string) $this->retry_for ) . '" />';
		wp_nonce_field( 'hoolaha_share_retry_' . $this->retry_for );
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

		$caption = isset( $_POST['hoolaha_share_caption'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['hoolaha_share_caption'] ) ) ) : '';
		if ( '' === $caption ) {
			delete_post_meta( $post_id, Share_Job::META_CAPTION );
		} else {
			update_post_meta( $post_id, Share_Job::META_CAPTION, mb_substr( $caption, 0, self::MAX_CAPTION ) );
		}
	}

	/**
	 * Overall status text.
	 *
	 * @param string $status Share_Result status.
	 */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			Share_Result::SCHEDULED => __( 'Waiting to share', 'hoolaha' ),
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
				default                => __( 'Skipped, channel not connected', 'hoolaha' ),
			};
		}
		return __( 'Failed', 'hoolaha' );
	}
}
