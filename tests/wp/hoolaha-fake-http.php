<?php
/**
 * Must-use plugin for tests/wp: Hoolaha and its cover image hosts answer at the HTTP layer.
 *
 * Reuses laws/Support/Fake_Hoolaha.php. WP-CLI and web requests share the fake's state through a
 * file in wp-content, so a key issued by `wp eval` is known to the Apache process.
 * Not modelled: redirects (the plugin sends redirection 0), delays, TLS.
 */

namespace Laws\Support {
	// Fake_Hoolaha only reads the clock from its Fake_Wp; this stands in for the in-memory WordPress, which has no place in real WordPress.
	if ( ! class_exists( Fake_Wp::class, false ) ) {
		final class Fake_Wp {
			public int $now = 0;
		}
	}
}

namespace {
	use Laws\Support\Fake_Hoolaha;
	use Laws\Support\Fake_Web;
	use Laws\Support\Http_Request;

	foreach ( array( 'Http_Server', 'Http_Request', 'Fake_Hoolaha', 'Fake_Web' ) as $hoolaha_fake_file ) {
		require_once WP_PLUGIN_DIR . '/hoolaha-wordpress/laws/Support/' . $hoolaha_fake_file . '.php';
	}

	/** Where the state lives; the run.sh scenario deletes it with the containers. */
	function hoolaha_fake_state_file(): string {
		return WP_CONTENT_DIR . '/hoolaha-fake-state.ser';
	}

	/** Everything the fake remembers, except its clock owner. @return array<string, mixed> */
	function hoolaha_fake_props( Fake_Hoolaha $fake ): array {
		$props = array();
		foreach ( ( new ReflectionObject( $fake ) )->getProperties() as $prop ) {
			if ( 'wp' !== $prop->getName() ) {
				$props[ $prop->getName() ] = $prop->getValue( $fake );
			}
		}
		return $props;
	}

	/** The one fake of this process, loaded from the shared file and saved at shutdown when it changed. */
	function hoolaha_fake(): Fake_Hoolaha {
		static $fake = null;
		if ( null !== $fake ) {
			return $fake;
		}
		$clock      = new Laws\Support\Fake_Wp();
		$clock->now = time();
		$fake       = new Fake_Hoolaha( $clock );
		$saved      = is_file( hoolaha_fake_state_file() ) ? unserialize( (string) file_get_contents( hoolaha_fake_state_file() ), array( 'allowed_classes' => array( Http_Request::class ) ) ) : false;
		if ( is_array( $saved ) ) {
			foreach ( ( new ReflectionObject( $fake ) )->getProperties() as $prop ) {
				if ( array_key_exists( $prop->getName(), $saved ) ) {
					$prop->setValue( $fake, $saved[ $prop->getName() ] );
				}
			}
		}
		$before = md5( serialize( hoolaha_fake_props( $fake ) ) );
		register_shutdown_function(
			static function () use ( $fake, $before ): void {
				$props = hoolaha_fake_props( $fake );
				if ( md5( serialize( $props ) ) !== $before ) {
					file_put_contents( hoolaha_fake_state_file(), serialize( $props ), LOCK_EX );
				}
			}
		);
		return $fake;
	}

	/** Cover image fixture: a real PNG, a page that is not an image, anything else 404. @return array{status: int, headers: array<string, string>, body: string} */
	function hoolaha_fake_cover( string $path ): array {
		return match ( $path ) {
			'/alpha.png' => array(
				'status'  => 200,
				'headers' => array( 'content-type' => 'image/png' ),
				'body'    => Fake_Web::image_bytes( 'png', 2048 ),
			),
			'/notimage.png' => array(
				'status'  => 200,
				'headers' => array( 'content-type' => 'image/png' ),
				'body'    => '<html>not an image</html>',
			),
			default => array(
				'status'  => 404,
				'headers' => array( 'content-type' => 'text/plain' ),
				'body'    => 'not found',
			),
		};
	}

	add_filter(
		'pre_http_request',
		static function ( $pre, array $args, string $url ) {
			$host     = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$hoolaha  = in_array( $host, Fake_Hoolaha::HOSTS, true );
			$fixtures = str_ends_with( $host, '.fixture.test' );
			if ( false !== $pre || ( ! $hoolaha && ! $fixtures ) ) {
				return $pre;
			}
			// Core checks this after pre_http_request, so a short circuit would skip it; keep it real.
			if ( ! empty( $args['reject_unsafe_urls'] ) && false === wp_http_validate_url( $url ) ) {
				return new WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
			}
			$parts = wp_parse_url( $url );
			$body  = $args['body'] ?? '';
			$req   = new Http_Request(
				strtoupper( (string) $args['method'] ),
				$url,
				strtolower( (string) ( $parts['scheme'] ?? '' ) ),
				$host,
				(int) ( $parts['port'] ?? 443 ),
				(string) ( $parts['path'] ?? '/' ),
				(string) ( $parts['query'] ?? '' ),
				array_map( 'strval', (array) $args['headers'] ),
				is_array( $body ) ? http_build_query( $body ) : (string) $body,
				$args,
				time()
			);
			$raw   = $hoolaha ? hoolaha_fake()->handle( $req ) : hoolaha_fake_cover( $req->path );
			if ( $raw instanceof WP_Error ) {
				return $raw;
			}
			$out = (string) ( $raw['body'] ?? '' );
			if ( ! empty( $args['limit_response_size'] ) ) {
				$out = substr( $out, 0, (int) $args['limit_response_size'] );
			}
			$response = array(
				'headers'  => array_change_key_case( $raw['headers'] ?? array(), CASE_LOWER ),
				'body'     => $out,
				'response' => array(
					'code'    => $raw['status'],
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
			if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
				file_put_contents( (string) $args['filename'], $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
				$response['body']     = '';
				$response['filename'] = $args['filename'];
			}
			if ( $fixtures ) {
				// The scenario reads this to see which covers were fetched.
				file_put_contents( WP_CONTENT_DIR . '/hoolaha-fake-web.log', $req->method . ' ' . $url . ' ' . $raw['status'] . "\n", FILE_APPEND | LOCK_EX );
			}
			return $response;
		},
		10,
		3
	);
}
