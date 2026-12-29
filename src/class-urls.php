<?php
/**
 * The only place that knows Hoolaha host names and web paths (story E4).
 *
 * @package Hoolaha
 */

namespace Hoolaha;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed URLs. The API host is never read from user input or the database.
 */
final class Urls {

	private const API_BASE = 'https://hoolaha.net/api';
	private const WEB_BASE = 'https://hoolaha.net';
	private const UTM      = 'utm_source=wordpress-plugin';

	/**
	 * API base without trailing slash. The HOOLAHA_API_BASE_URL constant in
	 * wp-config.php overrides it for staging or local work only.
	 */
	public static function api_base(): string {
		if ( defined( 'HOOLAHA_API_BASE_URL' ) && is_string( HOOLAHA_API_BASE_URL ) && '' !== HOOLAHA_API_BASE_URL ) {
			return rtrim( HOOLAHA_API_BASE_URL, '/' );
		}
		return self::API_BASE;
	}

	/** "Create free account" (A1). Carries the source tag and no site data. */
	public static function signup(): string {
		return self::WEB_BASE . '/register?' . self::UTM;
	}

	/** Terms of service (D1). */
	public static function terms(): string {
		return self::WEB_BASE . '/terms';
	}

	/** Privacy policy (D1). */
	public static function privacy(): string {
		return self::WEB_BASE . '/privacy';
	}

	/** Where a user creates an API key (A2). */
	public static function api_keys(): string {
		return self::WEB_BASE . '/settings/developer';
	}

	/** Where a user connects social channels (C1). */
	public static function connections(): string {
		return self::WEB_BASE . '/connections';
	}

	/** The Brands page. Opening a brand there puts its ID in the address (/brands/<id>/...) (A6). */
	public static function brands(): string {
		return self::WEB_BASE . '/brands';
	}

	/**
	 * Article factory page for a brand; its Integration tab lists URLs that contain the brand ID.
	 *
	 * @param string $brand_id Brand UUID, or '' for the brand picker.
	 */
	public static function article_factory( string $brand_id = '' ): string {
		return '' === $brand_id
			? self::WEB_BASE . '/article-factory'
			: self::WEB_BASE . '/brands/' . rawurlencode( $brand_id ) . '/article-factory';
	}

	/** Landing page for quota or empty-state messages (B6). */
	public static function home(): string {
		return self::WEB_BASE . '/';
	}
}
