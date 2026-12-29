<?php
/**
 * Transport over wp_remote_request.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Api;

use Hoolaha\Connection\Credentials;
use Hoolaha\Urls;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are fixed codes and are never printed raw; Activity\Explain writes the text people read.

/**
 * Sends authenticated JSON requests to Urls::api_base().
 */
class Wp_Transport implements Transport {

	/**
	 * Store the credentials source.
	 *
	 * @param Credentials $credentials Key source.
	 */
	public function __construct( private Credentials $credentials ) {}

	/**
	 * {@inheritDoc}
	 *
	 * @param string                    $method  Method.
	 * @param string                    $path    Path.
	 * @param array<string, mixed>|null $json    Body.
	 * @param array<string, string>     $headers Headers.
	 * @return array<string, mixed>
	 * @throws Api_Exception On any failure.
	 */
	public function request( string $method, string $path, ?array $json = null, array $headers = array() ): array {
		$key    = $this->credentials->key();
		$method = strtoupper( $method );
		$base   = Urls::api_base();

		// E8: no key, no call. Nothing is sent to Hoolaha before the user connects.
		if ( '' === $key ) {
			throw new Api_Exception( Api_Exception::UNAUTHORIZED );
		}
		// E4: the host is fixed; the path may only extend it, never replace it.
		if ( 0 !== strpos( $base, 'https://' ) || ! preg_match( '#^/(?!/)#', $path ) || ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
			throw new Api_Exception( Api_Exception::REJECTED );
		}

		$args = array(
			'method'              => $method,
			'timeout'             => 'GET' === $method ? 15 : 20,
			'redirection'         => 0,
			'sslverify'           => true,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => 5 * MB_IN_BYTES,
			// Our headers come last so a caller cannot replace the key.
			'headers'             => array_merge(
				array_filter( $headers, static fn( $name ) => 'authorization' !== strtolower( (string) $name ), ARRAY_FILTER_USE_KEY ),
				array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $key,
				)
			),
		);
		if ( null !== $json ) {
			$body = wp_json_encode( $json );
			if ( ! is_string( $body ) ) {
				throw new Api_Exception( Api_Exception::REJECTED );
			}
			$args['body']                    = $body;
			$args['headers']['Content-Type'] = 'application/json';
		}

		$response = wp_remote_request( $base . $path, $args );
		if ( is_wp_error( $response ) ) {
			$this->log( $method, $path, 0, (string) $response->get_error_code() );
			throw new Api_Exception( Api_Exception::UNREACHABLE );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $status < 200 || $status >= 300 ) {
			$code    = is_array( $decoded ) && isset( $decoded['code'] ) && is_string( $decoded['code'] ) ? $decoded['code'] : '';
			$details = is_array( $decoded ) && isset( $decoded['details'] ) && is_array( $decoded['details'] ) ? $decoded['details'] : array();
			$this->log( $method, $path, $status, $code );
			throw Api_Exception::from_response( $status, $code, $details );
		}

		// A JSON list is not an object; the callers validate the fields they need.
		if ( ! is_array( $decoded ) || ( array() !== $decoded && array_keys( $decoded ) === range( 0, count( $decoded ) - 1 ) ) ) {
			$this->log( $method, $path, $status, 'invalid_json' );
			throw new Api_Exception( Api_Exception::INVALID_RESPONSE, $status );
		}
		return $decoded;
	}

	/**
	 * Debug log line without headers, body or key (E10).
	 *
	 * @param string $method Method.
	 * @param string $path   Path.
	 * @param int    $status Status, 0 for none.
	 * @param string $code   Error code.
	 */
	private function log( string $method, string $path, int $status, string $code ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( sprintf( 'Hoolaha API %s %s -> %d %s', $method, $path, $status, sanitize_key( $code ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in debug log, no secrets.
		}
	}
}
