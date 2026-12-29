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
				'default'           => array(
					'platforms'        => array(),
					'post_types'       => array( 'post' ),
					'categories'       => array(),
					'require_approval' => false,
				),
			)
		);
		add_settings_section(
			'hoolaha_share',
			__( 'Share posts', 'hoolaha' ),
			'__return_false',
			'hoolaha',
			array(
				'before_section' => '<div class="hoolaha-card">',
				'after_section'  => '</div>',
			)
		);
		add_settings_field( 'hoolaha_share_platforms', __( 'Default channels', 'hoolaha' ), array( $this, 'render_field' ), 'hoolaha', 'hoolaha_share' );
		add_settings_field( 'hoolaha_share_types', __( 'Post types to share', 'hoolaha' ), array( $this, 'render_types' ), 'hoolaha', 'hoolaha_share' );
		add_settings_field( 'hoolaha_share_categories', __( 'Categories to share', 'hoolaha' ), array( $this, 'render_categories' ), 'hoolaha', 'hoolaha_share' );
		add_settings_field( 'hoolaha_share_approval', __( 'Approval', 'hoolaha' ), array( $this, 'render_approval' ), 'hoolaha', 'hoolaha_share' );
	}

	/**
	 * Keep only known platform ids, public post types and whole category IDs.
	 *
	 * @param mixed $value Submitted value.
	 * @return array{platforms: list<string>, post_types: list<string>, categories: list<int>, require_approval: bool}
	 */
	public function sanitize( $value ): array {
		$value = is_array( $value ) ? $value : array();
		$types = array_values( array_intersect( array_keys( self::public_types() ), self::strings( $value['post_types'] ?? null ) ) );
		$cats  = is_array( $value['categories'] ?? null ) ? array_filter( array_map( 'absint', array_filter( $value['categories'], 'is_scalar' ) ) ) : array();
		return array(
			'platforms'        => self::known( $value['platforms'] ?? null ),
			// None ticked cannot be told from "never saved": fall back to the default instead of sharing nothing.
			'post_types'       => array() !== $types ? $types : array( 'post' ),
			'categories'       => array_values( array_unique( $cats ) ),
			'require_approval' => ! empty( $value['require_approval'] ),
		);
	}

	/**
	 * Post types that may be shared, with their labels. Attachments never are.
	 *
	 * @return array<string, string>
	 */
	private static function public_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $type ) {
			if ( 'attachment' !== $name ) {
				$out[ $name ] = $type->label;
			}
		}
		return $out;
	}

	/**
	 * Strings of a list, nothing else.
	 *
	 * @param mixed $items Candidate list.
	 * @return list<string>
	 */
	private static function strings( mixed $items ): array {
		return is_array( $items ) ? array_values( array_filter( $items, 'is_string' ) ) : array();
	}

	/**
	 * Stored site settings.
	 *
	 * @return array<mixed>
	 */
	private static function stored(): array {
		$stored = get_option( Data::OPTION_SHARE_SETTINGS, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Post types that get shared. Default: posts.
	 *
	 * @return list<string>
	 */
	public static function post_types(): array {
		$types = self::strings( self::stored()['post_types'] ?? null );
		return array() !== $types ? $types : array( 'post' );
	}

	/**
	 * Category IDs that get shared. Empty means every category.
	 *
	 * @return list<int>
	 */
	public static function categories(): array {
		$cats = self::stored()['categories'] ?? null;
		return is_array( $cats ) ? array_values( array_filter( array_map( 'intval', array_filter( $cats, 'is_scalar' ) ) ) ) : array();
	}

	/** Whether publishing waits for an approval before anything is sent. */
	public static function requires_approval(): bool {
		return ! empty( self::stored()['require_approval'] );
	}

	/**
	 * Whether the site settings let this post's type and categories leave the site (C9).
	 *
	 * @param int  $post_id          Post ID.
	 * @param bool $check_categories Whether the category choice counts.
	 */
	public static function allows( int $post_id, bool $check_categories = true ): bool {
		$type = (string) get_post_type( $post_id );
		if ( ! in_array( $type, self::post_types(), true ) ) {
			return false;
		}
		$allowed = self::categories();
		// A type without categories (pages) is not held back by a category choice.
		if ( ! $check_categories || array() === $allowed || ! is_object_in_taxonomy( $type, 'category' ) ) {
			return true;
		}
		$have = wp_get_post_categories( $post_id );
		return is_array( $have ) && array() !== array_intersect( $allowed, array_map( 'intval', $have ) );
	}

	/**
	 * Chosen share time as a Unix timestamp, 0 for as soon as possible.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function share_at( int $post_id ): int {
		return max( 0, (int) get_post_meta( $post_id, Data::META_SHARE_AT, true ) );
	}

	/**
	 * Default platforms for the site. Empty means sharing is off site wide.
	 *
	 * @return list<string>
	 */
	public function defaults(): array {
		return self::known( self::stored()['platforms'] ?? null );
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
		echo '<fieldset aria-describedby="hoolaha_share_platforms_help"><legend class="screen-reader-text">' . esc_html__( 'Default channels', 'hoolaha' ) . '</legend>';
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
		echo '</fieldset><p class="description" id="hoolaha_share_platforms_help">' . esc_html__( 'New posts are shared to these channels when they are first published. Leave all unchecked to turn sharing off.', 'hoolaha' ) . '</p>';
	}

	/** Render the post type checkboxes. */
	public function render_types(): void {
		$selected = self::post_types();
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Post types to share', 'hoolaha' ) . '</legend>';
		foreach ( self::public_types() as $name => $label ) {
			printf(
				'<label style="display:block"><input type="checkbox" name="%1$s[post_types][]" value="%2$s"%3$s /> %4$s</label>',
				esc_attr( Data::OPTION_SHARE_SETTINGS ),
				esc_attr( $name ),
				checked( in_array( $name, $selected, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset>';
	}

	/** Render the category checkboxes. */
	public function render_categories(): void {
		$selected = self::categories();
		echo '<fieldset aria-describedby="hoolaha_share_categories_help"><legend class="screen-reader-text">' . esc_html__( 'Categories to share', 'hoolaha' ) . '</legend>';
		foreach ( get_categories( array( 'hide_empty' => false ) ) as $cat ) {
			printf(
				'<label style="display:block"><input type="checkbox" name="%1$s[categories][]" value="%2$d"%3$s /> %4$s</label>',
				esc_attr( Data::OPTION_SHARE_SETTINGS ),
				absint( $cat->term_id ),
				checked( in_array( (int) $cat->term_id, $selected, true ), true, false ),
				esc_html( $cat->name )
			);
		}
		echo '</fieldset><p class="description" id="hoolaha_share_categories_help">' . esc_html__( 'Only posts in these categories are shared. Leave all unchecked to share every category.', 'hoolaha' ) . '</p>';
	}

	/** Render the approval checkbox. */
	public function render_approval(): void {
		printf(
			'<label><input type="checkbox" name="%1$s[require_approval]" value="1"%2$s aria-describedby="hoolaha_share_approval_help" /> %3$s</label><p class="description" id="hoolaha_share_approval_help">%4$s</p>',
			esc_attr( Data::OPTION_SHARE_SETTINGS ),
			checked( self::requires_approval(), true, false ),
			esc_html__( 'Require approval before sharing', 'hoolaha' ),
			esc_html__( 'A published post waits until someone approves it in the Hoolaha box of the post editor. Nothing is sent before that.', 'hoolaha' )
		);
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
