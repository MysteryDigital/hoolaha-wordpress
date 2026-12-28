<?php
/**
 * Turns one Hoolaha article into one WordPress post.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Import;

use Hoolaha\Api\Api_Exception;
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
	 * @return array<string, list<int>>
	 */
	public function posts_by_slug( string $brand_id ): array {
		$map = array();
		foreach ( $this->query( $brand_id, null, -1 ) as $id ) {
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
	 * @return list<int>
	 */
	private function query( string $brand_id, ?string $slug, int $limit ): array {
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
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'fields'           => 'ids',
				'numberposts'      => $limit,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'no_found_rows'    => true,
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
	 * @return int|\WP_Error Post ID.
	 */
	public function import( string $brand_id, string $slug, bool $as_copy = false ): int|\WP_Error {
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
			return $this->create( $brand_id, $slug, $as_copy );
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
	 * @return int|\WP_Error Post ID.
	 */
	private function create( string $brand_id, string $slug, bool $as_copy ): int|\WP_Error {
		$existing = $this->find_posts( $brand_id, $slug );
		if ( $existing && ! $as_copy ) {
			return $existing[0];
		}

		try {
			$article = $this->articles->get_article( $brand_id, $slug );
		} catch ( Api_Exception $e ) {
			return new \WP_Error( 'hoolaha_api_' . $e->reason(), $e->user_message() );
		}
		// A copy is only for a newer article: the flag comes from the browser.
		if ( $existing && ! self::is_newer( $article['published_at'] ?? null, (int) end( $existing ) ) ) {
			return $existing[0];
		}

		$options = $this->settings->get();
		$blocks  = wp_kses_post( $this->converter->convert( $article['markdown'] ) );
		// E5: the body is untrusted.
		if ( $options['disclosure_enabled'] && '' !== $options['disclosure_text'] ) {
			$note   = "<!-- wp:paragraph -->\n<p>" . esc_html( $options['disclosure_text'] ) . "</p>\n<!-- /wp:paragraph -->";
			$blocks = 'top' === $options['disclosure_position'] ? $note . "\n\n" . $blocks : $blocks . "\n\n" . $note;
		}

		// A copy is always a draft, and a user who cannot publish never gets a published post (B5, B9).
		$status = $as_copy || ( 'publish' === $options['status'] && ! current_user_can( 'publish_posts' ) ) ? 'draft' : $options['status'];
		$title  = sanitize_text_field( $article['title'] );
		$args   = array(
			'post_type'    => 'post',
			'post_title'   => $title,
			'post_content' => $blocks,
			'post_excerpt' => sanitize_textarea_field( $article['excerpt'] ),
			'post_status'  => $status,
			'post_author'  => $options['author'] > 0 ? $options['author'] : get_current_user_id(),
		);
		if ( $options['category'] > 0 ) {
			$args['post_category'] = array( $options['category'] );
		}
		if ( '' !== $options['tags'] ) {
			$args['tags_input'] = array_map( 'trim', explode( ',', $options['tags'] ) );
		}

		$post_id = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, Data::META_BRAND_ID, $brand_id );
		update_post_meta( $post_id, Data::META_ARTICLE_SLUG, $slug );
		update_post_meta( $post_id, Data::META_PUBLISHED_AT, (string) ( $article['published_at'] ?? '' ) );

		// A cover that fails to download never blocks the import.
		if ( ! empty( $article['cover_image_url'] ) ) {
			$this->sideload->sideload_cover( $article['cover_image_url'], $post_id, $title );
		}

		return $post_id;
	}
}
