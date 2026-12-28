<?php
/**
 * Cover image download into the media library (E6).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Only HTTPS, only real images, at most 10 MB. download_url() uses wp_safe_remote_get,
 * which refuses private addresses; link-local ones and redirects are handled here.
 */
class Media_Sideload {

	private const MAX_BYTES = 10 * 1024 * 1024;
	private const TYPES     = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
		'image/gif'  => 'gif',
	);

	/**
	 * Download a cover and set it as the featured image.
	 *
	 * @param string $url     Cover URL from Hoolaha.
	 * @param int    $post_id Post to attach to.
	 * @param string $title   Attachment title.
	 * @return int|\WP_Error Attachment ID.
	 */
	public function sideload_cover( string $url, int $post_id, string $title ): int|\WP_Error {
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return new \WP_Error( 'hoolaha_cover_scheme', 'Cover image is not an HTTPS URL.' );
		}

		// WordPress's own check misses link-local addresses such as the cloud metadata one (169.254.169.254).
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$ip   = gethostbyname( $host );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) && false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return new \WP_Error( 'hoolaha_cover_host', 'Cover image is on a private address.' );
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$cap = static function ( array $args ): array {
			$args['limit_response_size'] = self::MAX_BYTES;
			// shortcut: no redirects, because core would follow an https cover into http; follow by hand if a CDN needs it.
			$args['redirection'] = 0;
			return $args;
		};
		add_filter( 'http_request_args', $cap );
		$tmp = download_url( $url, 20 );
		remove_filter( 'http_request_args', $cap );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$size = filesize( $tmp );
		$mime = wp_get_image_mime( $tmp );
		// Reads the bytes, ignores the server's Content-Type.
		if ( false === $size || $size >= self::MAX_BYTES || false === $mime || ! isset( self::TYPES[ $mime ] ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'hoolaha_cover_type', 'Cover image is too large or not a supported image type.' );
		}

		$id = media_handle_sideload(
			array(
				'name'     => sanitize_file_name( ( '' === sanitize_title( $title ) ? 'cover' : sanitize_title( $title ) ) . '.' . self::TYPES[ $mime ] ),
				'tmp_name' => $tmp,
			),
			$post_id,
			$title
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}

		set_post_thumbnail( $post_id, $id );
		return $id;
	}
}
