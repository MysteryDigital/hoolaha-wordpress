<?php
/**
 * Turns one Hoolaha article into one WordPress post.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Import;

use Hoolaha\Api\Api_Exception;
use Hoolaha\Activity\Explain;
use Hoolaha\Activity\Log;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Idempotent on (brand ID, slug) through post meta. Never overwrites an existing post (B2, B9).
 */
class Importer {

	/**
	 * Store dependencies.
	 *
	 * @param Articles_Api       $articles  Articles API.
	 * @param Import_Settings    $settings  Import defaults.
	 * @param Media_Sideload     $sideload  Cover downloader.
	 * @param Markdown_To_Blocks $converter Markdown converter.
	 */
	public function __construct(
		private Articles_Api $articles,
		private Import_Settings $settings,
		private Media_Sideload $sideload,
		private Markdown_To_Blocks $converter
	) {}

	/**
	 * IDs of posts imported from this article, oldest first. Trashed posts do not count, so the article can be imported again.
	 *
	 * @param string $brand_id Brand UUID.
	 * @param string $slug     Article slug.
	 * @return list<int>
	 */
	public function find_posts( string $brand_id, string $slug ): array {
		return $this->query( $brand_id, $slug, 50 );
	}

	/**
	 * Every imported post of the brand by article slug: one query for the whole list screen.
	 *
	 * @param string $brand_id Brand UUID.
	 * @param bool   $trashed  Count trashed posts too: automatic import must not bring back what the editor threw away.
	 * @return array<string, list<int>>
	 */
	public function posts_by_slug( string $brand_id, bool $trashed = false ): array {
		$map = array();
		foreach ( $this->query( $brand_id, null, -1, $trashed ) as $id ) {
			$map[ (string) get_post_meta( $id, Data::META_ARTICLE_SLUG, true ) ][] = $id;
		}
		return $map;
	}

	/**
	 * Imported posts of a brand, optionally of one article.
	 *
	 * @param string      $brand_id Brand UUID.
	 * @param string|null $slug     Article slug.
	 * @param int         $limit    Most posts, -1 for all.
	 * @param bool        $trashed  Include trashed posts.
	 * @return list<int>
	 */
	private function query( string $brand_id, ?string $slug, int $limit, bool $trashed = false ): array {
		$meta = array(
			array(
				'key'   => Data::META_BRAND_ID,
				'value' => $brand_id,
			),
		);
		if ( null !== $slug ) {
			$meta[] = array(
				'key'   => Data::META_ARTICLE_SLUG,
				'value' => $slug,
			);
		}
		$ids = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => $trashed ? array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ) : array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'fields'           => 'ids',
				'numberposts'      => $limit,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Other plugins must not hide posts here: a hidden post would be imported twice.
				'suppress_filters' => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Dedup lookup by design, small result set.
				'meta_query'       => $meta,
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Whether the article was published after the import. Only publishedAt exists upstream, so "newer" is a heuristic (B9).
	 *
	 * @param string|null $published_at Article date from Hoolaha.
	 * @param int         $post_id      Imported post.
	 */
	public static function is_newer( ?string $published_at, int $post_id ): bool {
		$when     = $published_at ? strtotime( $published_at ) : false;
		$imported = (string) get_post_meta( $post_id, Data::META_PUBLISHED_AT, true );
		return false !== $when && '' !== $imported && $when > (int) strtotime( $imported );
	}

	/**
	 * Import an article.
	 *
	 * @param string $brand_id Brand UUID.
	 * @param string $slug     Article slug.
	 * @param bool   $as_copy  Import again as a separate draft (B9). Without it an existing post is returned untouched.
	 * @param bool   $draft    Always a draft, whatever the default status (automatic import never publishes, B5).
	 * @return int|\WP_Error Post ID.
	 */
	public function import( string $brand_id, string $slug, bool $as_copy = false, bool $draft = false ): int|\WP_Error {
		if ( ! wp_is_uuid( $brand_id ) || '' === $slug ) {
			return new \WP_Error( 'hoolaha_invalid', __( 'The brand ID or the article is not valid.', 'hoolaha' ) );
		}

		// Two requests (double click, two editors) would both find nothing and both insert.
		$lock = 'hoolaha_import_lock_' . md5( $brand_id . ':' . $slug );
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock, 0 ) < 2 * MINUTE_IN_SECONDS ) {
				$busy = $this->find_posts( $brand_id, $slug );
				return $busy ? $busy[0] : new \WP_Error( 'hoolaha_busy', __( 'This article is being imported. Reload in a moment.', 'hoolaha' ) );
			}
			update_option( $lock, time(), false );
			// A crashed import left the lock behind.
		}
		try {
			return $this->create( $brand_id, $slug, $as_copy, $draft );
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * Create the post under the lock.
	 *
	 * @param string $brand_id Brand UUID.
	 * @param string $slug     Article slug.
	 * @param bool   $as_copy  Import again as a separate draft.
	 * @param bool   $draft    Always a draft.
	 * @return int|\WP_Error Post ID.
	 */
	private function create( string $brand_id, string $slug, bool $as_copy, bool $draft ): int|\WP_Error {
		$existing = $this->find_posts( $brand_id, $slug );
		if ( $existing && ! $as_copy ) {
			return $existing[0];
		}

		try {
			$article = $this->articles->get_article( $brand_id, $slug );
		} catch ( Api_Exception $e ) {
			Log::problem( Log::TYPE_IMPORT, sprintf( /* translators: %s: article slug. */ __( 'Importing the article "%s" failed', 'hoolaha' ), Explain::clip( $slug ) ), $e->reason() );
			return new \WP_Error( 'hoolaha_api_' . $e->reason(), $e->user_message() );
		}
		// A copy is only for a newer article: the flag comes from the browser.
		if ( $existing && ! self::is_newer( $article['published_at'] ?? null, (int) end( $existing ) ) ) {
			return $existing[0];
		}

		$options = $this->settings->get();
		$blocks  = wp_kses_post( $this->converter->convert( $article['markdown'] ) );
		// E5: the body is untrusted.
		$body = $blocks;
		if ( $options['disclosure_enabled'] && '' !== $options['disclosure_text'] ) {
			$note   = "<!-- wp:paragraph -->\n<p>" . esc_html( $options['disclosure_text'] ) . "</p>\n<!-- /wp:paragraph -->";
			$blocks = 'top' === $options['disclosure_position'] ? $note . "\n\n" . $blocks : $blocks . "\n\n" . $note;
		}

		// A copy is always a draft, and a user who cannot publish never gets a published post (B5, B9).
		$status  = $as_copy || $draft || ( 'publish' === $options['status'] && ! current_user_can( 'publish_posts' ) ) ? 'draft' : $options['status'];
		$title   = sanitize_text_field( $article['title'] );
		$excerpt = sanitize_textarea_field( $article['excerpt'] );
		if ( '' === $excerpt ) {
			// Nothing came from Hoolaha: a plain-text start of the body, so search results and SEO plugins have something.
			$excerpt = wp_trim_words( sanitize_text_field( wp_strip_all_tags( $body ) ), 55 );
		}
		$author = $options['author'] > 0 ? $options['author'] : get_current_user_id();
		if ( 0 === $author ) {
			// wp-cron has no current user, and a post with author 0 drops out of every author list.
			$admins = get_users(
				array(
					'role'    => 'administrator',
					'number'  => 1,
					'orderby' => 'ID',
					'fields'  => 'ID',
				)
			);
			$author = (int) ( $admins[0] ?? 0 );
		}
		$args = array(
			'post_type'    => 'post',
			'post_title'   => $title,
			'post_content' => $blocks,
			'post_excerpt' => $excerpt,
			'post_status'  => $status,
			'post_author'  => $author,
		);
		if ( $options['category'] > 0 ) {
			$args['post_category'] = array( $options['category'] );
		}
		if ( '' !== $options['tags'] ) {
			$args['tags_input'] = array_map( 'trim', explode( ',', $options['tags'] ) );
		}

		$post_id = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $post_id ) ) {
			Log::problem( Log::TYPE_IMPORT, sprintf( /* translators: %s: article title. */ __( 'Importing "%s" failed', 'hoolaha' ), Explain::clip( $title ) ), 'save_failed' );
			return $post_id;
		}

		update_post_meta( $post_id, Data::META_BRAND_ID, $brand_id );
		update_post_meta( $post_id, Data::META_ARTICLE_SLUG, $slug );
		update_post_meta( $post_id, Data::META_PUBLISHED_AT, (string) ( $article['published_at'] ?? '' ) );

		/**
		 * Whether to write the SEO title and description for Yoast SEO and Rank Math. Return false to leave them to the site.
		 *
		 * @param bool $write   Default true.
		 * @param int  $post_id The imported post.
		 */
		if ( apply_filters( 'hoolaha_import_seo_meta', true, $post_id ) ) {
			// Plain text only: these fields are printed into <title> and meta tags by other plugins.
			$seo_title = sanitize_text_field( wp_strip_all_tags( $title ) );
			$seo_desc  = sanitize_text_field( wp_strip_all_tags( $excerpt ) );
			foreach ( array(
				'_yoast_wpseo_title'    => $seo_title,
				'rank_math_title'       => $seo_title,
				'_yoast_wpseo_metadesc' => $seo_desc,
				'rank_math_description' => $seo_desc,
			) as $key => $value ) {
				// An empty value would blank the SEO plugin's own fallback.
				if ( '' !== $value ) {
					update_post_meta( $post_id, $key, wp_slash( $value ) );
				}
			}
		}

		// A cover that fails to download never blocks the import, and the one log line says so.
		$cover = ! empty( $article['cover_image_url'] ) ? $this->sideload->sideload_cover( $article['cover_image_url'], $post_id, $title ) : 0;
		if ( is_wp_error( $cover ) ) {
			Log::problem( Log::TYPE_IMPORT, sprintf( /* translators: 1: article title, 2: post status. */ __( 'Imported "%1$s" as %2$s', 'hoolaha' ), Explain::clip( $title ), $status ), 'cover_failed' );
		} else {
			Log::add( Log::TYPE_IMPORT, sprintf( /* translators: 1: article title, 2: post status. */ __( 'Imported "%1$s" as %2$s.', 'hoolaha' ), Explain::clip( $title ), $status ) );
		}

		return $post_id;
	}
}
