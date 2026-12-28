<?php
/**
 * HTTP transport to the Hoolaha API.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Api;

defined( 'ABSPATH' ) || exit;

/**
 * One authenticated JSON call. The real implementation is Wp_Transport; tests fake this.
 */
interface Transport {

	/**
	 * Send a request to Hoolaha. The base URL is Urls::api_base() and the
	 * bearer key comes from Credentials, never from the caller.
	 *
	 * @param string                    $method  GET or POST.
	 * @param string                    $path    Path starting with "/", already percent-encoded.
	 * @param array<string, mixed>|null $json    Body, JSON encoded by the transport; null for none.
	 * @param array<string, string>     $headers Extra headers, e.g. Idempotency-Key.
	 * @return array<string, mixed> Decoded JSON object of a 2xx response.
	 * @throws Api_Exception On any failure; never carries the key or the raw response.
	 */
	public function request( string $method, string $path, ?array $json = null, array $headers = array() ): array;
}
