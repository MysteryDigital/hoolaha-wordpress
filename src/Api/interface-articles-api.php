<?php
/**
 * Article factory read API.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Needs a key with the articlefactory scope. Read-only. All methods throw Api_Exception.
 *
 * @phpstan-type Article_Summary array{slug: string, title: string, excerpt: string, cover_image_url: string|null, published_at: string|null}
 * @phpstan-type Article array{title: string, excerpt: string, cover_image_url: string|null, published_at: string|null, markdown: string}
 * @phpstan-type Quota array{used: int, cap: int, period_start: string, period_end: string}
 */
interface Articles_Api {

	/**
	 * Newest-first published articles of a brand, at most 100, no paging.
	 * An unknown brand ID looks the same as a brand without articles: an empty list.
	 *
	 * @param string $brand_id Brand UUID; callers validate it with wp_is_uuid() first.
	 * @return list<Article_Summary>
	 */
	public function list_articles( string $brand_id ): array;

	/**
	 * One published article. published_at is an RFC 3339 string.
	 *
	 * @param string $brand_id Brand UUID.
	 * @param string $slug     Slug from list_articles(); percent-encoded by the implementation.
	 * @return Article
	 * @throws Api_Exception NOT_FOUND for a draft, deleted, unknown or foreign article.
	 */
	public function get_article( string $brand_id, string $slug ): array;

	/**
	 * Monthly article quota of the account (articles generated, not articles read).
	 * Dates are RFC 3339 strings.
	 *
	 * @return Quota
	 */
	public function get_quota(): array;
}
