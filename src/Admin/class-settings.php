<?php
/**
 * Settings page (Settings API) and API key storage.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Settings > Hoolaha.
 */
class Settings {

	public const OPTION_KEY = 'hoolaha_api_key';
	private const GROUP     = 'hoolaha_settings';
	private const SLUG      = 'hoolaha';

	/**
	 * Register admin hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * API key: HOOLAHA_API_KEY constant (wp-config.php) wins over the stored option.
	 */
	public static function get_api_key(): string {
		if ( defined( 'HOOLAHA_API_KEY' ) && '' !== HOOLAHA_API_KEY ) {
			return (string) HOOLAHA_API_KEY;
		}
		return (string) get_option( self::OPTION_KEY, '' );
	}

	/**
	 * Add the settings menu entry.
	 */
	public function add_page(): void {
		add_options_page(
			__( 'Hoolaha', 'hoolaha' ),
			__( 'Hoolaha', 'hoolaha' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the option, section and field.
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			self::OPTION_KEY,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_key_value' ),
				'default'           => '',
			)
		);

		add_settings_section( 'hoolaha_main', '', '__return_false', self::SLUG );
		add_settings_field(
			self::OPTION_KEY,
			__( 'API key', 'hoolaha' ),
			array( $this, 'render_key_field' ),
			self::SLUG
		);
	}

	/**
	 * Keep the stored key when the (masked) field is submitted empty.
	 *
	 * @param mixed $value Submitted value.
	 */
	public function sanitize_key_value( $value ): string {
		$value = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		return '' === $value ? (string) get_option( self::OPTION_KEY, '' ) : $value;
	}

	/**
	 * Render the key field; the stored value is never printed back.
	 */
	public function render_key_field(): void {
		$locked = defined( 'HOOLAHA_API_KEY' ) && '' !== HOOLAHA_API_KEY;
		if ( $locked ) {
			echo '<p>' . esc_html__( 'Set by the HOOLAHA_API_KEY constant in wp-config.php.', 'hoolaha' ) . '</p>';
			return;
		}
		printf(
			'<input type="password" class="regular-text" name="%1$s" value="" autocomplete="off" placeholder="%2$s" />',
			esc_attr( self::OPTION_KEY ),
			esc_attr( '' === self::get_api_key() ? '' : __( 'Saved. Leave blank to keep.', 'hoolaha' ) )
		);
	}

	/**
	 * Render the settings page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1><form method="post" action="options.php">';
		settings_fields( self::GROUP );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form></div>';
	}
}
