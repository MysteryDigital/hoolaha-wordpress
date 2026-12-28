<?php
/**
 * Every option, post meta key and cron event the plugin owns. uninstall.php
 * reads this list, so a new key MUST be added here (story E15).
 *
 * @package Hoolaha
 */

namespace Hoolaha;

defined( 'ABSPATH' ) || exit;

/**
 * Storage names. Values are never read here, only named.
 */
final class Data {

	/** Secret. Not autoloaded. Owner: Connect. */
	public const OPTION_API_KEY = 'hoolaha_api_key';
	/** Brand UUID whose articles this site imports and whose channels it shares to. Owner: Connect. */
	public const OPTION_BRAND_ID = 'hoolaha_brand_id';
	/** Cached probe result, see Connection\Connection_Status. Not autoloaded. Owner: Connect. */
	public const OPTION_CONNECTION = 'hoolaha_connection';
	/** Import defaults and disclosure. Owner: Import. */
	public const OPTION_IMPORT_SETTINGS = 'hoolaha_import_settings';
	/** Default share channels. Owner: Share. */
	public const OPTION_SHARE_SETTINGS = 'hoolaha_share_settings';

	/** Hoolaha brand UUID an imported post came from. Owner: Import. */
	public const META_BRAND_ID = '_hoolaha_brand_id';
	/** Hoolaha article slug; with the brand ID it is the dedup key (B2). Owner: Import. */
	public const META_ARTICLE_SLUG = '_hoolaha_article_slug';
	/** The article's publishedAt string at import time. Owner: Import. */
	public const META_PUBLISHED_AT = '_hoolaha_published_at';
	/** Value '0' when sharing is switched off for this post; absent means on. Owner: Share. */
	public const META_SHARE_ENABLED = '_hoolaha_share_enabled';
	/** Platform ids (array of strings) chosen for this post; absent means site defaults. Owner: Share. */
	public const META_SHARE_PLATFORMS = '_hoolaha_share_platforms';
	/** Integer revision that goes into the Idempotency-Key. Owner: Share. */
	public const META_SHARE_REV = '_hoolaha_share_rev';
	/** Caption override for the shared post. Owner: Share. */
	public const META_SHARE_CAPTION = '_hoolaha_share_caption';
	/** Share_Result array, see doc/design/v1-architecture.md. Owner: Share. */
	public const META_SHARE_RESULT = '_hoolaha_share_result';

	/** Single cron event, args: array( int $post_id ). Owner: Share. */
	public const CRON_SHARE = 'hoolaha_share_post';

	/**
	 * Option names to delete on uninstall.
	 *
	 * @return list<string>
	 */
	public static function options(): array {
		return array(
			self::OPTION_API_KEY,
			self::OPTION_BRAND_ID,
			self::OPTION_CONNECTION,
			self::OPTION_IMPORT_SETTINGS,
			self::OPTION_SHARE_SETTINGS,
		);
	}

	/**
	 * Post meta keys to delete on uninstall.
	 *
	 * @return list<string>
	 */
	public static function post_meta(): array {
		return array(
			self::META_BRAND_ID,
			self::META_ARTICLE_SLUG,
			self::META_PUBLISHED_AT,
			self::META_SHARE_ENABLED,
			self::META_SHARE_PLATFORMS,
			self::META_SHARE_REV,
			self::META_SHARE_CAPTION,
			self::META_SHARE_RESULT,
		);
	}
}
