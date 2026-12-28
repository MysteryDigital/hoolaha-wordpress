<?php
/**
 * Admin notices: first-run welcome and revoked key.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Admin;

use Hoolaha\Connection\Connection_Status;

defined( 'ABSPATH' ) || exit;

/**
 * Only for users who can manage options, only on a few screens.
 */
class Notices {

	/**
	 * Store the status source.
	 *
	 * @param Connection_Status $status Cached state.
	 */
	public function __construct( private Connection_Status $status ) {}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Print the notice that fits the state and screen.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen ) {
			return;
		}
		$state = $this->status->state();
		$url   = esc_url( Settings::url() );

		// The Plugins list only: a hint, not a nag on every screen (D4).
		if ( Connection_Status::NONE === $state && 'plugins' === $screen->id ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Hoolaha is installed. Connect it to import articles and share posts.', 'hoolaha' ) . ' <a href="' . $url . '">' . esc_html__( 'Set up Hoolaha', 'hoolaha' ) . '</a></p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL escaped above.
		} elseif ( Connection_Status::UNAUTHORIZED === $state && in_array( $screen->id, array( 'edit-post', 'posts_page_hoolaha-articles' ), true ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Hoolaha no longer accepts your API key, so importing and sharing are paused. Your site works as before.', 'hoolaha' ) . ' <a href="' . $url . '">' . esc_html__( 'Reconnect', 'hoolaha' ) . '</a></p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL escaped above.
		}
	}
}
