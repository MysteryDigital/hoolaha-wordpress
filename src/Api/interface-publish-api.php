<?php
/**
 * Publish API (create and publish a social post).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Needs a key with the publish scope. All methods throw Api_Exception.
 *
 * Channel status is posted, failed or skipped. Post status is queued (no
 * channel outcome yet), posted, partial or failed. A skipped channel carries a
 * reason: not_connected, platform_unsupported or plan_restricted.
 *
 * @phpstan-type Channel array{brand_id: string, platform: string, display_handle: string}
 * @phpstan-type Channel_Outcome array{platform: string, status: string, platform_post_id: string|null, published_at: string|null, error_code: string|null, error_message: string|null, retryable: bool, reason: string|null}
 * @phpstan-type Post_Result array{post_id: string, status: string, channels: list<Channel_Outcome>}
 */
interface Publish_Api {

	/**
	 * Active connections of the account across all brands.
	 *
	 * @return list<Channel>
	 */
	public function list_channels(): array;

	/**
	 * Create a post and publish it now to already connected channels.
	 * Same key and same content returns the original result and never posts twice.
	 * Same key and different content throws CONFLICT (idempotency_key_reuse).
	 * A channel that is not connected throws REJECTED with error_code
	 * channel_not_connected and details['platforms'].
	 *
	 * @param string      $idempotency_key 1-128 printable ASCII characters; the plugin uses "<wpPostId>:<rev>".
	 * @param string      $brand_id        Brand UUID from list_channels().
	 * @param string      $text            Post text, non-empty.
	 * @param string[]    $platforms       One to ten platform ids from list_channels(): linkedin, x, facebook, bluesky.
	 * @param string|null $language        BCP 47 tag or null.
	 * @return Post_Result
	 */
	public function submit_post( string $idempotency_key, string $brand_id, string $text, array $platforms, ?string $language = null ): array;

	/**
	 * Current result of a post created through submit_post().
	 *
	 * @param string $post_id Hoolaha post ID.
	 * @return Post_Result
	 * @throws Api_Exception NOT_FOUND for a post not created through this API.
	 */
	public function get_post( string $post_id ): array;
}
