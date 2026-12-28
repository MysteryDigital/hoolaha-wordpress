<?php
/**
 * Posts > Hoolaha articles: list the brand's articles and import one.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Import;

use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Data;
use Hoolaha\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen and the admin-post import action.
 */
class Articles_Screen {

	public const ACTION = 'hoolaha_import_article';
	public const SLUG   = 'hoolaha-articles';

	/**
	 * Store dependencies.
	 *
	 * @param Articles_Api      $articles Articles API.
	 * @param Connection_Status $status   Connection state.
	 * @param Importer          $importer Importer.
	 */
	public function __construct( private Articles_Api $articles, private Connection_Status $status, private Importer $importer ) {}

	/** Register admin hooks. */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_import' ) );
	}

	/** Submenu of Posts. */
	public function add_page(): void {
		add_posts_page( __( 'Hoolaha articles', 'hoolaha' ), __( 'Hoolaha articles', 'hoolaha' ), 'edit_posts', self::SLUG, array( $this, 'render' ) );
	}

	/** Admin-post handler: nonce, capability, import, redirect. */
	public function handle_import(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to import articles.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}

		$list = admin_url( 'edit.php?page=' . self::SLUG );
		$slug = isset( $_POST['slug'] ) && is_string( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
		$copy = ! empty( $_POST['copy'] );
		$id   = (string) get_option( Data::OPTION_BRAND_ID, '' );

		if ( ! $this->status->articles_enabled() ) {
			$this->fail( __( 'Connect Hoolaha with an article factory key first.', 'hoolaha' ) );
		} elseif ( ! preg_match( '/^[\p{L}\p{N}-]+$/u', $slug ) ) {
			// Same alphabet Hoolaha uses; keeps path tricks out.
			$this->fail( __( 'That article is not valid.', 'hoolaha' ) );
		} else {
			$post_id = $this->importer->import( $id, $slug, $copy );
			if ( ! is_wp_error( $post_id ) ) {
				$this->finish( (string) get_edit_post_link( $post_id, 'raw' ) );
				return;
			}
			$this->note_revoked( str_replace( 'hoolaha_api_', '', (string) $post_id->get_error_code() ) );
			$this->fail( $post_id->get_error_message() );
		}
		$this->finish( $list );
	}

	/**
	 * A refused key is only known to the cached state after a probe: probe now so the revoked-key notice shows (A5).
	 *
	 * @param string $reason Api_Exception reason.
	 */
	private function note_revoked( string $reason ): void {
		if ( Api_Exception::UNAUTHORIZED === $reason ) {
			$this->status->check();
		}
	}

	/**
	 * Keep the error for the next page load (a URL parameter would let anyone write text into the page).
	 *
	 * @param string $message Plain text.
	 */
	private function fail( string $message ): void {
		set_transient( 'hoolaha_import_error_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
	}

	/**
	 * Redirect and stop. Split out so tests can replace it.
	 *
	 * @param string $url Target.
	 */
	protected function finish( string $url ): void {
		wp_safe_redirect( $url );
		exit;
	}

	/** Print the screen. */
	public function render(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to import articles.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'Hoolaha articles', 'hoolaha' ) . '</h1>';

		$key = 'hoolaha_import_error_' . get_current_user_id();
		$err = get_transient( $key );
		if ( is_string( $err ) && '' !== $err ) {
			delete_transient( $key );
			echo '<div class="notice notice-error"><p>' . esc_html( $err ) . '</p></div>';
		}

		$brand    = (string) get_option( Data::OPTION_BRAND_ID, '' );
		$settings = admin_url( 'options-general.php?page=hoolaha' );
		if ( '' === $brand || ! $this->status->articles_enabled() ) {
			// A refused key has its own Reconnect notice; do not stack a second prompt on it (D4).
			if ( '' !== $brand && Connection_Status::UNAUTHORIZED === $this->status->state() ) {
				echo '</div>';
				return;
			}
			$this->notice(
				'warning',
				'' === $brand
					? __( 'Add your Hoolaha brand ID in the settings to see your articles.', 'hoolaha' )
					: __( 'Connect Hoolaha with a key that has the article factory scope to see your articles.', 'hoolaha' ),
				$settings,
				__( 'Open Hoolaha settings', 'hoolaha' )
			);
			echo '</div>';
			return;
		}

		try {
			$articles = $this->articles->list_articles( $brand );
		} catch ( Api_Exception $e ) {
			$this->note_revoked( $e->reason() );
			// A refused key already has its own Reconnect notice above; a second prompt would nag (D4).
			if ( Api_Exception::UNAUTHORIZED !== $e->reason() ) {
				$this->notice( 'error', $e->user_message(), $settings, __( 'Open Hoolaha settings', 'hoolaha' ) );
			}
			echo '</div>';
			return;
		}

		$this->quota_notice( $brand );

		if ( ! $articles ) {
			$this->notice( 'info', __( 'No articles were found for this brand ID. Check the ID, or write an article in Hoolaha first.', 'hoolaha' ), Urls::article_factory( $brand ), __( 'Open the article factory', 'hoolaha' ) );
			echo '</div>';
			return;
		}

		$posts = $this->importer->posts_by_slug( $brand );
		echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Articles from Hoolaha', 'hoolaha' ) . '</caption><thead><tr><th>' . esc_html__( 'Title', 'hoolaha' ) . '</th><th>' . esc_html__( 'Published', 'hoolaha' ) . '</th><th>' . esc_html__( 'Status', 'hoolaha' ) . '</th><th>' . esc_html__( 'Action', 'hoolaha' ) . '</th></tr></thead><tbody>';
		foreach ( $articles as $article ) {
			$this->row( $article, $posts[ $article['slug'] ] ?? array() );
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Warn when the monthly quota is used up. A failed quota call is not worth an error here.
	 *
	 * @param string $brand Brand UUID.
	 */
	private function quota_notice( string $brand ): void {
		try {
			$quota = $this->articles->get_quota();
		} catch ( Api_Exception ) {
			return;
		}
		if ( $quota['used'] < $quota['cap'] ) {
			return;
		}
		$end = strtotime( $quota['period_end'] );
		$this->notice(
			'warning',
			sprintf(
				/* translators: 1: monthly article limit, 2: date the limit resets. */
				__( 'You have used all %1$d articles of your monthly Hoolaha quota. No new articles are written until %2$s. You can still import the ones below.', 'hoolaha' ),
				$quota['cap'],
				false === $end ? $quota['period_end'] : wp_date( (string) get_option( 'date_format' ), $end )
			),
			Urls::article_factory( $brand ),
			__( 'See plans on Hoolaha', 'hoolaha' )
		);
	}

	/**
	 * One table row.
	 *
	 * @param array{slug: string, title: string, published_at: string|null, excerpt?: string, cover_image_url?: string|null} $article Summary.
	 * @phpstan-param list<int> $posts
	 * @param array                                                                                                          $posts Posts already imported from it.
	 */
	private function row( array $article, array $posts ): void {
		$when  = $article['published_at'] ? strtotime( $article['published_at'] ) : false;
		$newer = $posts && Importer::is_newer( $article['published_at'], (int) end( $posts ) );

		echo '<tr><td>' . esc_html( $article['title'] ) . '</td>';
		echo '<td>' . ( false === $when ? '&mdash;' : esc_html( (string) wp_date( (string) get_option( 'date_format' ), $when ) ) ) . '</td><td>';
		if ( ! $posts ) {
			esc_html_e( 'Not imported', 'hoolaha' );
		} elseif ( $newer ) {
			esc_html_e( 'Newer version available', 'hoolaha' );
		} else {
			esc_html_e( 'Imported', 'hoolaha' );
		}
		echo '</td><td>';
		if ( $posts ) {
			/* translators: %s: article title. */
			echo '<a href="' . esc_url( (string) get_edit_post_link( $posts[0], 'raw' ) ) . '" aria-label="' . esc_attr( sprintf( __( 'Edit imported post: %s', 'hoolaha' ), $article['title'] ) ) . '">' . esc_html__( 'Edit imported post', 'hoolaha' ) . '</a> ';
		}
		if ( ! $posts || $newer ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
			wp_nonce_field( self::ACTION );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="slug" value="' . esc_attr( $article['slug'] ) . '" />';
			if ( $newer ) {
				echo '<input type="hidden" name="copy" value="1" />';
			}
			/* translators: %s: article title. */
			$label = $newer ? __( 'Import newer version of "%s" as a new draft', 'hoolaha' ) : __( 'Import "%s"', 'hoolaha' );
			submit_button( $newer ? __( 'Import newer version as a new draft', 'hoolaha' ) : __( 'Import', 'hoolaha' ), 'secondary small', '', false, array( 'aria-label' => sprintf( $label, $article['title'] ) ) );
			echo '</form>';
		}
		echo '</td></tr>';
	}

	/**
	 * A notice with one link.
	 *
	 * @param string $type  error, warning or info.
	 * @param string $text  Message.
	 * @param string $url   Link target.
	 * @param string $label Link text.
	 */
	private function notice( string $type, string $text, string $url, string $label ): void {
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $text ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p></div>';
	}
}
