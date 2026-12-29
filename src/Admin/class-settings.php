<?php
/**
 * Settings page (Settings API), API key and brand ID.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Admin;

use Hoolaha\Activity\Diagnostics;
use Hoolaha\Activity\Log_Screen;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use Hoolaha\Connection\Key_Store;
use Hoolaha\Data;
use Hoolaha\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Settings > Hoolaha.
 */
class Settings {

	public const OPTION_KEY = 'hoolaha_api_key';
	private const GROUP     = 'hoolaha_settings';
	private const SLUG      = 'hoolaha';
	/** Seconds a probe result is trusted when the page is opened. */
	private const CACHE_TTL = 300;

	/**
	 * Last brand ID probed, because WordPress can run a sanitize callback twice per save.
	 *
	 * @var string
	 */
	private string $probed = '';

	/**
	 * Store dependencies.
	 *
	 * @param Credentials       $credentials Key source.
	 * @param Key_Store         $keys        Disconnect.
	 * @param Connection_Status $status      Cached state and probe.
	 * @param Articles_Api      $articles    Used to check the brand ID.
	 */
	public function __construct(
		private Credentials $credentials,
		private Key_Store $keys,
		private Connection_Status $status,
		private Articles_Api $articles
	) {}

	/**
	 * Register admin hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_hoolaha_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_hoolaha_check_connection', array( $this, 'handle_check' ) );
		// Probe right after a key is stored, so the status is fresh on the redirect back.
		add_action( 'add_option_' . self::OPTION_KEY, array( $this, 'on_key_saved' ), 10, 0 );
		add_action( 'update_option_' . self::OPTION_KEY, array( $this, 'on_key_saved' ), 10, 0 );
	}

	/**
	 * API key: HOOLAHA_API_KEY constant (wp-config.php) wins over the stored option.
	 */
	public static function get_api_key(): string {
		return ( new Credentials() )->key();
	}

	/** Address of the settings page. */
	public static function url(): string {
		return admin_url( 'options-general.php?page=' . self::SLUG );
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
	 * Register the options, section and fields. The key is registered first: the
	 * Settings API stores options in this order and the brand check needs the key.
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			self::OPTION_KEY,
			// No 'default': core re-adds an option whose value equals its registered default, and that resets the autoload flag (E1).
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_key_value' ),
			)
		);
		register_setting(
			self::GROUP,
			Data::OPTION_BRAND_ID,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_brand_id' ),
				'default'           => '',
			)
		);

		add_settings_section(
			'hoolaha_main',
			'',
			array( $this, 'render_disclosure' ),
			self::SLUG,
			array(
				'before_section' => '<div class="hoolaha-card">',
				'after_section'  => '</div>',
			)
		);
		add_settings_field( self::OPTION_KEY, __( 'API key', 'hoolaha' ), array( $this, 'render_key_field' ), self::SLUG, 'hoolaha_main', array( 'label_for' => self::OPTION_KEY ) );
		add_settings_field( Data::OPTION_BRAND_ID, __( 'Brand ID', 'hoolaha' ), array( $this, 'render_brand_field' ), self::SLUG, 'hoolaha_main', array( 'label_for' => Data::OPTION_BRAND_ID ) );
	}

	/**
	 * Keep the stored key when the (masked) field is submitted empty or the key is locked.
	 *
	 * @param mixed $value Submitted value.
	 */
	public function sanitize_key_value( $value ): string {
		$value = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		return '' === $value || $this->credentials->is_locked() ? (string) get_option( self::OPTION_KEY, '' ) : $value;
	}

	/**
	 * Validate the brand ID and check it against the article index (A6).
	 * Hoolaha answers an empty list for unknown brands, so a wrong ID shows as "no articles".
	 *
	 * @param mixed $value Submitted value.
	 */
	public function sanitize_brand_id( $value ): string {
		$value = is_string( $value ) ? strtolower( trim( sanitize_text_field( $value ) ) ) : '';
		if ( '' === $value ) {
			return '';
		}
		if ( ! wp_is_uuid( $value ) ) {
			add_settings_error( self::GROUP, 'hoolaha_brand', __( 'The brand ID must look like 123e4567-e89b-12d3-a456-426614174000. The previous value was kept.', 'hoolaha' ) );
			return (string) get_option( Data::OPTION_BRAND_ID, '' );
		}
		if ( $value === $this->probed || ! $this->credentials->has_key() ) {
			return $value;
		}
		$this->probed = $value;
		try {
			$count = count( $this->articles->list_articles( $value ) );
		} catch ( Api_Exception $e ) {
			add_settings_error( self::GROUP, 'hoolaha_brand', $e->user_message() );
			return $value;
		}
		if ( 0 === $count ) {
			add_settings_error( self::GROUP, 'hoolaha_brand', __( 'No published articles were found for this brand ID. Check the ID in Hoolaha.', 'hoolaha' ), 'warning' );
		} else {
			/* translators: %d: number of articles. */
			add_settings_error( self::GROUP, 'hoolaha_brand', sprintf( _n( 'Brand found: %d article is ready to import.', 'Brand found: %d articles are ready to import.', $count, 'hoolaha' ), $count ), 'success' );
		}
		return $value;
	}

	/** Probe after the key option was written. */
	public function on_key_saved(): void {
		$this->status->check();
	}

	/**
	 * Disconnect: clear the key and the cached state.
	 */
	public function handle_disconnect(): void {
		$this->authorise( 'hoolaha_disconnect' );
		$this->finish( $this->keys->clear() ? 'disconnected' : 'locked' );
	}

	/**
	 * Run a fresh probe.
	 */
	public function handle_check(): void {
		$this->authorise( 'hoolaha_check_connection' );
		$this->status->check();
		$this->finish( 'checked' );
	}

	/**
	 * Capability and nonce for an admin-post action (E2, E3).
	 *
	 * @param string $action Nonce action.
	 */
	private function authorise( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirect back to the page.
	 *
	 * @param string $notice Notice code shown by render_page().
	 */
	private function finish( string $notice ): never {
		wp_safe_redirect( add_query_arg( 'hoolaha_notice', $notice, self::url() ) );
		exit;
	}

	/**
	 * Data disclosure and consent, printed before the key field (D1).
	 */
	public function render_disclosure(): void {
		echo '<h2>' . esc_html__( 'What is sent to Hoolaha', 'hoolaha' ) . '</h2>';
		echo '<p>' . esc_html__( 'Nothing is sent until you save an API key. After that, the plugin talks only to hoolaha.net, and only for the features you use:', 'hoolaha' ) . '</p><ul class="ul-disc">';
		echo '<li>' . esc_html__( 'Every request carries your API key.', 'hoolaha' ) . '</li>';
		echo '<li>' . esc_html__( 'Importing articles: the brand ID, and the article you pick. Cover images are downloaded to your site from Hoolaha or, for stock covers, from Pexels (images.pexels.com).', 'hoolaha' ) . '</li>';
		echo '<li>' . esc_html__( 'Sharing posts: only for posts you publish with sharing on, the title, excerpt and link of the post (the link contains your site address).', 'hoolaha' ) . '</li>';
		echo '</ul><p>' . esc_html__( 'No tracking and no analytics. Disconnecting stops all calls at once.', 'hoolaha' ) . '</p>';
		printf(
			'<p>%s</p>',
			sprintf(
				/* translators: 1: link to the Hoolaha terms, 2: link to the Hoolaha privacy policy. */
				esc_html__( 'By saving a key you agree to the %1$s and the %2$s.', 'hoolaha' ),
				'<a href="' . esc_url( Urls::terms() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Hoolaha terms', 'hoolaha' ) . '</a>',
				'<a href="' . esc_url( Urls::privacy() ) . '" target="_blank" rel="noopener">' . esc_html__( 'privacy policy', 'hoolaha' ) . '</a>'
			) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Parts are escaped above.
		);
	}

	/**
	 * Render the key field; the stored value is never printed back.
	 */
	public function render_key_field(): void {
		if ( $this->credentials->is_locked() ) {
			echo '<p>' . esc_html__( 'Set by the HOOLAHA_API_KEY constant in wp-config.php.', 'hoolaha' ) . '</p>';
			return;
		}
		printf(
			'<input type="password" class="regular-text" id="%1$s" name="%1$s" value="" autocomplete="off" placeholder="%2$s" aria-describedby="hoolaha_api_key_help" />',
			esc_attr( self::OPTION_KEY ),
			esc_attr( $this->credentials->has_key() ? __( 'Saved. Leave blank to keep.', 'hoolaha' ) : '' )
		);
		echo '<p class="description" id="hoolaha_api_key_help">' . sprintf(
			/* translators: %s: link to the Hoolaha API key page. */
			esc_html__( 'Create a key with the articlefactory scope to import articles and the publish scope to share posts. %s', 'hoolaha' ),
			'<a href="' . esc_url( Urls::api_keys() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Create an API key', 'hoolaha' ) . '</a>'
		) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Parts are escaped above.
	}

	/**
	 * Render the brand ID field.
	 */
	public function render_brand_field(): void {
		$brand = (string) get_option( Data::OPTION_BRAND_ID, '' );
		printf(
			'<input type="text" class="regular-text code" id="%1$s" name="%1$s" value="%2$s" autocomplete="off" aria-describedby="hoolaha_brand_id_help" />',
			esc_attr( Data::OPTION_BRAND_ID ),
			esc_attr( $brand )
		);
		echo '<p class="description" id="hoolaha_brand_id_help">' . sprintf(
			/* translators: %s: link to the Hoolaha Brands page. */
			esc_html__( 'The brand whose articles this site imports and whose channels it shares to. To find its ID, open the brand in Hoolaha: the ID is the long code in the address bar after /brands/. %s', 'hoolaha' ),
			'<a href="' . esc_url( Urls::brands() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the Brands page in Hoolaha', 'hoolaha' ) . '</a>'
		) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Parts are escaped above.
	}

	/**
	 * Render the settings page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( $this->credentials->has_key() && time() - $this->status->checked_at() > self::CACHE_TTL ) {
			$this->status->check();
		}

		echo '<div class="wrap hoolaha-admin"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		$this->render_notice();
		if ( $this->credentials->has_key() ) {
			$this->render_status();
			$this->render_health_line();
		} else {
			( new Welcome_Screen() )->render();
		}
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Deleting the plugin removes its settings, the API key and the connection data. Your posts, imported articles and media stay.', 'hoolaha' ) . '</p></div>';
	}

	/**
	 * Result of a button press, from a whitelist (the query value is never printed).
	 */
	private function render_notice(): void {
		$messages = array(
			'disconnected' => __( 'Disconnected. Nothing is sent to Hoolaha any more.', 'hoolaha' ),
			'checked'      => __( 'Connection checked.', 'hoolaha' ),
			'locked'       => __( 'The key is set in wp-config.php. Remove HOOLAHA_API_KEY there to disconnect.', 'hoolaha' ),
		);
		$code     = isset( $_GET['hoolaha_notice'] ) && is_string( $_GET['hoolaha_notice'] ) ? sanitize_key( wp_unslash( $_GET['hoolaha_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message selector.
		if ( isset( $messages[ $code ] ) ) {
			echo '<div class="notice notice-info is-dismissible" role="status"><p>' . esc_html( $messages[ $code ] ) . '</p></div>';
		}
	}

	/**
	 * Connection status per feature plus re-check and disconnect buttons.
	 */
	private function render_status(): void {
		$states = array(
			Connection_Status::CONNECTED    => __( 'Connected', 'hoolaha' ),
			Connection_Status::UNAUTHORIZED => __( 'Invalid or revoked key', 'hoolaha' ),
			Connection_Status::UNREACHABLE  => __( 'Hoolaha could not be reached', 'hoolaha' ),
			Connection_Status::NONE         => __( 'Not checked yet', 'hoolaha' ),
		);
		$ok     = __( 'Working', 'hoolaha' );
		$no     = __( 'Refused by Hoolaha. The key may lack the scope.', 'hoolaha' );
		$maybe  = __( 'Unknown', 'hoolaha' );
		$label  = array(
			'ok'      => $ok,
			'denied'  => $no,
			'unknown' => $maybe,
		);

		$state = $this->status->state();
		$tone  = array(
			Connection_Status::CONNECTED    => 'ok',
			Connection_Status::UNAUTHORIZED => 'problem',
			Connection_Status::UNREACHABLE  => 'warning',
		);
		$dot   = array(
			'ok'      => 'ok',
			'denied'  => 'problem',
			'unknown' => 'neutral',
		);

		echo '<div class="hoolaha-card"><h2>' . esc_html__( 'Connection', 'hoolaha' ) . '</h2>';
		echo '<p role="status"><span class="hoolaha-pill hoolaha-pill--' . esc_attr( $tone[ $state ] ?? 'neutral' ) . '"><strong>' . esc_html( $states[ $state ] ?? $states[ Connection_Status::NONE ] ) . '</strong></span></p><ul class="hoolaha-features">';
		foreach (
			array(
				'articles' => __( 'Import articles (scope articlefactory):', 'hoolaha' ),
				'share'    => __( 'Share posts (scope publish):', 'hoolaha' ),
			) as $feature => $title
		) {
			$result = $this->status->feature( $feature );
			echo '<li>' . esc_html( $title ) . ' <span class="hoolaha-pill hoolaha-pill--' . esc_attr( $dot[ $result ] ?? 'neutral' ) . '">' . esc_html( $label[ $result ] ?? $maybe ) . '</span></li>';
		}
		echo '</ul><div class="hoolaha-actions">';

		$this->action_form( 'hoolaha_check_connection', __( 'Check again', 'hoolaha' ), false );
		if ( ! $this->credentials->is_locked() ) {
			$this->action_form( 'hoolaha_disconnect', __( 'Disconnect', 'hoolaha' ), true );
		}
		echo '</div></div>';
	}

	/** One line with the number of findings and a link to the full panel. */
	private function render_health_line(): void {
		$count = count( ( new Diagnostics( $this->credentials, $this->status ) )->findings() );
		$text  = __( 'Hoolaha health: everything looks fine.', 'hoolaha' );
		if ( $count > 0 ) {
			/* translators: %d: number of findings. */
			$text = sprintf( _n( 'Hoolaha health: %d thing needs your attention.', 'Hoolaha health: %d things need your attention.', $count, 'hoolaha' ), $count );
		}
		echo '<p role="status">' . esc_html( $text ) . ' <a href="' . esc_url( Log_Screen::url() ) . '">' . esc_html__( 'See details and the log', 'hoolaha' ) . '</a></p>';
	}

	/**
	 * A one-button POST form for an admin-post action.
	 *
	 * @param string $action Action and nonce action.
	 * @param string $label  Button text.
	 * @param bool   $danger Style as a delete button.
	 */
	private function action_form( string $action, string $label, bool $danger ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( $action );
		submit_button( $label, $danger ? 'delete' : 'secondary', '', false );
		echo '</form>';
	}
}
