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

	public const ACTION      = 'hoolaha_import_article';
	public const BULK_ACTION = 'hoolaha_bulk_import';
	public const SLUG        = 'hoolaha-articles';
	/** One request imports each article with a download or two; more would run into the PHP time limit. */
	public const BULK_MAX = 20;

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
		add_action( 'admin_post_' . self::BULK_ACTION, array( $this, 'handle_bulk' ) );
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

	/** Admin-post handler for the bulk action: every article goes through Importer::import() like a single import. */
	public function handle_bulk(): void {
		check_admin_referer( self::BULK_ACTION );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to import articles.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}

		$list = admin_url( 'edit.php?page=' . self::SLUG );
		$id   = (string) get_option( Data::OPTION_BRAND_ID, '' );
		if ( ! $this->status->articles_enabled() ) {
			$this->fail( __( 'Connect Hoolaha with an article factory key first.', 'hoolaha' ) );
			$this->finish( $list );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each item is sanitized and checked against the slug alphabet below.
		$raw   = isset( $_POST['slugs'] ) && is_array( $_POST['slugs'] ) ? wp_unslash( $_POST['slugs'] ) : array();
		$slugs = array();
		foreach ( (array) $raw as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$slug = sanitize_text_field( $item );
			// Same alphabet as the single import.
			if ( preg_match( '/^[\p{L}\p{N}-]+$/u', $slug ) ) {
				$slugs[ $slug ] = $slug;
			}
		}
		if ( ! $slugs ) {
			$this->fail( __( 'Select at least one article to import.', 'hoolaha' ) );
			$this->finish( $list );
			return;
		}

		$lines = array();
		foreach ( array_slice( array_values( $slugs ), 0, self::BULK_MAX ) as $slug ) {
			if ( $this->importer->find_posts( $id, $slug ) ) {
				/* translators: %s: article slug. */
				$lines[] = sprintf( __( '%s: already imported, left as it is.', 'hoolaha' ), $slug );
				continue;
			}
			$post_id = $this->importer->import( $id, $slug );
			if ( ! is_wp_error( $post_id ) ) {
				/* translators: %s: article slug. */
				$lines[] = sprintf( __( '%s: imported.', 'hoolaha' ), $slug );
				continue;
			}
			/* translators: 1: article slug, 2: reason. */
			$lines[] = sprintf( __( '%1$s: not imported. %2$s', 'hoolaha' ), $slug, $post_id->get_error_message() );
			$reason  = str_replace( 'hoolaha_api_', '', (string) $post_id->get_error_code() );
			$this->note_revoked( $reason );
			if ( $reason !== (string) $post_id->get_error_code() && Api_Exception::NOT_FOUND !== $reason ) {
				// Hoolaha itself failed (key, outage, rate limit): the next ones would fail the same way.
				$lines[] = __( 'Stopped here. The remaining articles were not tried.', 'hoolaha' );
				break;
			}
		}//end foreach
		if ( count( $slugs ) > self::BULK_MAX ) {
			/* translators: %d: most articles per bulk import. */
			$lines[] = sprintf( __( 'Only the first %d articles were imported. Select the rest again.', 'hoolaha' ), self::BULK_MAX );
		}
		set_transient( 'hoolaha_import_summary_' . get_current_user_id(), $lines, MINUTE_IN_SECONDS );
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

		echo '<div class="wrap hoolaha-admin"><h1>' . esc_html__( 'Hoolaha articles', 'hoolaha' ) . '</h1>';

		$key = 'hoolaha_import_error_' . get_current_user_id();
		$err = get_transient( $key );
		if ( is_string( $err ) && '' !== $err ) {
			delete_transient( $key );
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $err ) . '</p></div>';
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
		$this->summary_notice();

		if ( ! $articles ) {
			// Hoolaha answers an unknown brand ID exactly like a brand without articles, so the screen cannot tell which it is.
			$this->notice( 'info', __( 'No articles were found. The brand ID may be wrong, or this brand has no published articles yet. Check the ID in the settings, or write an article in Hoolaha first.', 'hoolaha' ), Urls::article_factory( $brand ), __( 'Open the article factory', 'hoolaha' ) );
			echo '</div>';
			return;
		}

		$range    = $this->date_range();
		$articles = array_values( array_filter( $articles, fn( array $a ): bool => $this->in_range( $a['published_at'], $range ) ) );
		$this->filter_form( $range );
		if ( ! $articles ) {
			$this->notice( 'info', __( 'No articles were published in this period.', 'hoolaha' ), admin_url( 'edit.php?page=' . self::SLUG ), __( 'Show all articles', 'hoolaha' ) );
			echo '</div>';
			return;
		}

		$posts = $this->importer->posts_by_slug( $brand );
		// The checkboxes belong to this form through their form attribute: a form inside a form is not valid HTML, and each row has its own.
		echo '<form id="hoolaha-bulk" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::BULK_ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::BULK_ACTION ) . '" />';
		submit_button( __( 'Import selected', 'hoolaha' ), 'secondary', 'submit', false );
		/* translators: %d: most articles per bulk import. */
		echo ' <span class="description">' . esc_html( sprintf( __( 'Up to %d at a time. Articles you already imported are left as they are.', 'hoolaha' ), self::BULK_MAX ) ) . '</span></form>';
		echo '<div class="hoolaha-table" role="region" tabindex="0" aria-label="' . esc_attr__( 'Articles from Hoolaha', 'hoolaha' ) . '"><table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Articles from Hoolaha', 'hoolaha' ) . '</caption><thead><tr><td class="check-column"></td><th scope="col">' . esc_html__( 'Title', 'hoolaha' ) . '</th><th scope="col">' . esc_html__( 'Published', 'hoolaha' ) . '</th><th scope="col">' . esc_html__( 'Status', 'hoolaha' ) . '</th><th scope="col">' . esc_html__( 'Action', 'hoolaha' ) . '</th></tr></thead><tbody>';
		foreach ( $articles as $article ) {
			$this->row( $article, $posts[ $article['slug'] ] ?? array() );
		}
		echo '</tbody></table></div></div>';
	}

	/** The per-article result of the last bulk import, shown once. */
	private function summary_notice(): void {
		$key   = 'hoolaha_import_summary_' . get_current_user_id();
		$lines = get_transient( $key );
		if ( ! is_array( $lines ) || ! $lines ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-info" role="status"><p>' . esc_html__( 'Bulk import finished.', 'hoolaha' ) . '</p><ul>';
		foreach ( $lines as $line ) {
			if ( is_string( $line ) ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
		}
		echo '</ul></div>';
	}

	/**
	 * The date filter from the query string. A date that is not a real Y-m-d is ignored and says so.
	 *
	 * @return array{from: string, to: string}
	 */
	private function date_range(): array {
		$range = array(
			'from' => '',
			'to'   => '',
		);
		foreach ( array_keys( $range ) as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
			$value = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
			if ( '' === $value ) {
				continue;
			}
			if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				$range[ $name ] = $value;
			} else {
				$this->notice_text( 'error', __( 'That date is not valid. Use the format year-month-day, for example 2026-01-31.', 'hoolaha' ) );
			}
		}
		if ( '' !== $range['from'] && '' !== $range['to'] && $range['from'] > $range['to'] ) {
			$this->notice_text( 'error', __( 'The "from" date is after the "to" date, so the filter was ignored.', 'hoolaha' ) );
			return array(
				'from' => '',
				'to'   => '',
			);
		}
		return $range;
	}

	/**
	 * Whether an article falls in the range, by the day it shows on the screen. Without a date it only shows when no filter is set.
	 *
	 * @param string|null                     $published_at Article date.
	 * @param array{from: string, to: string} $range        Filter.
	 */
	private function in_range( ?string $published_at, array $range ): bool {
		if ( '' === $range['from'] && '' === $range['to'] ) {
			return true;
		}
		$when = $published_at ? strtotime( $published_at ) : false;
		if ( false === $when ) {
			return false;
		}
		$day = (string) wp_date( 'Y-m-d', $when );
		return ( '' === $range['from'] || $day >= $range['from'] ) && ( '' === $range['to'] || $day <= $range['to'] );
	}

	/**
	 * The from and to form: a GET form, nothing to change.
	 *
	 * @param array{from: string, to: string} $range Current filter.
	 */
	private function filter_form( array $range ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<label for="hoolaha-from">' . esc_html__( 'Published from', 'hoolaha' ) . '</label> <input type="date" id="hoolaha-from" name="from" value="' . esc_attr( $range['from'] ) . '" /> ';
		echo '<label for="hoolaha-to">' . esc_html__( 'to', 'hoolaha' ) . '</label> <input type="date" id="hoolaha-to" name="to" value="' . esc_attr( $range['to'] ) . '" /> ';
		submit_button( __( 'Filter', 'hoolaha' ), 'secondary', '', false );
		echo '</form>';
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

		echo '<tr><th scope="row" class="check-column">';
		if ( ! $posts ) {
			/* translators: %s: article title. */
			echo '<input type="checkbox" form="hoolaha-bulk" name="slugs[]" value="' . esc_attr( $article['slug'] ) . '" aria-label="' . esc_attr( sprintf( __( 'Select "%s"', 'hoolaha' ), $article['title'] ) ) . '" />';
		}
		echo '</th><td>' . esc_html( $article['title'] ) . '</td>';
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
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hoolaha-inline">';
			wp_nonce_field( self::ACTION );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="slug" value="' . esc_attr( $article['slug'] ) . '" />';
			if ( $newer ) {
				echo '<input type="hidden" name="copy" value="1" />';
			}
			if ( $newer ) {
				/* translators: %s: article title. */
				$label = __( 'Import newer version of "%s" as a new draft', 'hoolaha' );
			} else {
				/* translators: %s: article title. */
				$label = __( 'Import "%s"', 'hoolaha' );
			}
			submit_button( $newer ? __( 'Import newer version as a new draft', 'hoolaha' ) : __( 'Import', 'hoolaha' ), 'secondary small', '', false, array( 'aria-label' => sprintf( $label, $article['title'] ) ) );
			echo '</form>';
		}
		echo '</td></tr>';
	}

	/**
	 * A notice without a link.
	 *
	 * @param string $type error, warning or info.
	 * @param string $text Message.
	 */
	private function notice_text( string $type, string $text ): void {
		echo '<div class="notice notice-' . esc_attr( $type ) . '" role="alert"><p>' . esc_html( $text ) . '</p></div>';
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
