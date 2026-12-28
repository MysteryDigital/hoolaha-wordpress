<?php
/**
 * Tools > Hoolaha activity: read-only list of imports and shares (story C13).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Activity;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only. Prints what Log stored, escaped.
 */
class Log_Screen {

	public const SLUG = 'hoolaha-activity';

	/** Register admin hooks. */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
	}

	/** Submenu of Tools. */
	public function add_page(): void {
		add_submenu_page( 'tools.php', __( 'Hoolaha activity', 'hoolaha' ), __( 'Hoolaha activity', 'hoolaha' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
	}

	/** Print the screen. */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Hoolaha activity', 'hoolaha' ) . '</h1>';

		$entries = Log::recent( 100 );
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'Nothing has been imported or shared yet. Imports and shares appear here.', 'hoolaha' ) . '</p></div>';
			return;
		}

		echo '<p>' . esc_html__( 'The latest imports and shares, newest first.', 'hoolaha' ) . '</p>';
		echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Hoolaha imports and shares', 'hoolaha' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'When', 'hoolaha' ) . '</th><th scope="col">' . esc_html__( 'Type', 'hoolaha' ) . '</th><th scope="col">' . esc_html__( 'What happened', 'hoolaha' ) . '</th></tr></thead><tbody>';
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $entries as $entry ) {
			echo '<tr><td>' . esc_html( (string) wp_date( $format, $entry['time'] ) ) . '</td><td>';
			echo esc_html( Log::TYPE_IMPORT === $entry['type'] ? __( 'Import', 'hoolaha' ) : __( 'Share', 'hoolaha' ) );
			echo '</td><td>' . esc_html( $entry['message'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
