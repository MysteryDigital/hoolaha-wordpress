<?php
/**
 * Site-wide share defaults and per-post share choices.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Share;

use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Publish_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Data;
use Hoolaha\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Default channels (option) and the channel list of the configured brand. The
 * section sits on the Connect page (slug hoolaha) and saves with its form.
 */
class Share_Settings {

	/**
	 * Platform ids Hoolaha accepts, with their labels. Anything else is dropped.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'linkedin' => 'LinkedIn',
			'x'        => 'X',
			'facebook' => 'Facebook',
			'bluesky'  => 'Bluesky',
		);
	}

	/**
	 * Store dependencies.
	 *
	 * @param Publish_Api       $publish Publish API.
	 * @param Connection_Status $status  Connection state.
	 */
	public function __construct( private Publish_Api $publish, private Connection_Status $status ) {}

	/** Register the settings section (admin only). */
	public function register(): void {
		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'register_settings' ) );
		}
	}

	/** Register the option, section and field on the Hoolaha settings page. */
	public function register_settings(): void {
		add_option( Data::OPTION_SHARE_SETTINGS, array(), '', false );
		register_setting(
			'hoolaha_settings',
			Data::OPTION_SHARE_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array( 'platforms' => array() ),
			)
		);
		add_settings_section( 'hoolaha_share', __( 'Share posts', 'hoolaha' ), '__return_false', 'hoolaha' );
		add_settings_field( 'hoolaha_share_platforms', __( 'Default channels', 'hoolaha' ), array( $this, 'render_field' ), 'hoolaha', 'hoolaha_share' );
	}

	/**
	 * Keep only known platform ids.
	 *
	 * @param mixed $value Submitted value.
	 * @return array{platforms: list<string>}
	 */
	public function sanitize( $value ): array {
		return array( 'platforms' => self::known( is_array( $value ) ? ( $value['platforms'] ?? null ) : null ) );
	}

	/**
	 * Default platforms for the site. Empty means sharing is off site wide.
	 *
	 * @return list<string>
	 */
	public function defaults(): array {
		$stored = get_option( Data::OPTION_SHARE_SETTINGS, array() );
		return self::known( is_array( $stored ) ? ( $stored['platforms'] ?? null ) : null );
	}

	/**
	 * Whether sharing is on for the post (meta '0' switches it off).
	 *
	 * @param int $post_id Post ID.
	 */
	public function is_enabled( int $post_id ): bool {
		return '0' !== (string) get_post_meta( $post_id, Data::META_SHARE_ENABLED, true );
	}

	/**
	 * Platforms to share a post to: its own choice, else the site defaults. Empty when switched off.
	 *
	 * @param int $post_id Post ID.
	 * @return list<string>
	 */
	public function platforms_for_post( int $post_id ): array {
		if ( ! $this->is_enabled( $post_id ) ) {
			return array();
		}
		$own = self::known( get_post_meta( $post_id, Data::META_SHARE_PLATFORMS, true ) );
		return array() !== $own ? $own : $this->defaults();
	}

	/**
	 * Connected channels of the configured brand.
	 *
	 * @return list<array{brand_id: string, platform: string, display_handle: string}>
	 * @throws Api_Exception When Hoolaha cannot be reached.
	 */
	public function channels(): array {
		$brand = (string) get_option( Data::OPTION_BRAND_ID, '' );
		if ( '' === $brand || ! $this->status->share_enabled() ) {
			return array();
		}
		// The editor renders this on every save: keep one live call per few minutes, not per page view.
		$cache = 'hoolaha_channels_' . md5( $brand );
		$all   = get_transient( $cache );
		if ( ! is_array( $all ) ) {
			$all = $this->publish->list_channels();
			set_transient( $cache, $all, 5 * MINUTE_IN_SECONDS );
		}
		return array_values(
			array_filter(
				$all,
				static fn( array $c ): bool => $c['brand_id'] === $brand && isset( self::labels()[ $c['platform'] ] )
			)
		);
	}

	/** Render the default channel checkboxes. */
	public function render_field(): void {
		if ( ! $this->status->share_enabled() ) {
			echo '<p>' . esc_html__( 'Connect Hoolaha with a key that has the publish scope to share posts.', 'hoolaha' ) . '</p>';
			return;
		}
		try {
			$channels = $this->channels();
		} catch ( Api_Exception $e ) {
			echo '<p>' . esc_html( $e->user_message() ) . '</p>';
			return;
		}
		if ( array() === $channels ) {
			printf(
				'<p>%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a></p>',
				esc_html__( 'No channel is connected for this brand yet.', 'hoolaha' ),
				esc_url( Urls::connections() ),
				esc_html__( 'Connect a channel on Hoolaha', 'hoolaha' )
			);
			return;
		}
		$selected = $this->defaults();
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Default channels', 'hoolaha' ) . '</legend>';
		foreach ( $channels as $c ) {
			printf(
				'<label style="display:block"><input type="checkbox" name="%1$s[platforms][]" value="%2$s"%3$s /> %4$s <span class="description">%5$s</span></label>',
				esc_attr( Data::OPTION_SHARE_SETTINGS ),
				esc_attr( $c['platform'] ),
				checked( in_array( $c['platform'], $selected, true ), true, false ),
				esc_html( self::labels()[ $c['platform'] ] ),
				esc_html( $c['display_handle'] )
			);
		}
		echo '</fieldset><p class="description">' . esc_html__( 'New posts are shared to these channels when they are first published. Leave all unchecked to turn sharing off.', 'hoolaha' ) . '</p>';
	}

	/**
	 * Whitelist platform ids.
	 *
	 * @param mixed $value Candidate list.
	 * @return list<string>
	 */
	public static function known( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( $value, static fn( $p ): bool => is_string( $p ) && isset( self::labels()[ $p ] ) ) ) );
	}
}
