<?php
/**
 * Site Health > Info section for Hoolaha (story E11).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Admin;

use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use Hoolaha\Data;
use Hoolaha\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Support data. The key shows as its last four characters at most and is flagged private,
 * so "Copy site info to clipboard" leaves it out.
 */
class Site_Health {

	/**
	 * Store dependencies.
	 *
	 * @param Credentials       $credentials Key source.
	 * @param Connection_Status $status      Cached state.
	 */
	public function __construct( private Credentials $credentials, private Connection_Status $status ) {}

	/** Register hooks. */
	public function register(): void {
		add_filter( 'debug_information', array( $this, 'add_section' ) );
	}

	/**
	 * Add the section.
	 *
	 * @param mixed $info Site Health sections.
	 * @return array<string, mixed>
	 */
	public function add_section( $info ): array {
		$info = is_array( $info ) ? $info : array();
		$key  = $this->credentials->key();
		$yes  = __( 'Yes', 'hoolaha' );
		$no   = __( 'No', 'hoolaha' );
		$host = (string) wp_parse_url( Urls::api_base(), PHP_URL_HOST );

		$info['hoolaha'] = array(
			'label'  => __( 'Hoolaha', 'hoolaha' ),
			'fields' => array(
				'state'   => array(
					'label' => __( 'Connection', 'hoolaha' ),
					'value' => $this->status->state(),
				),
				'brand'   => array(
					'label' => __( 'Brand ID', 'hoolaha' ),
					'value' => (string) get_option( Data::OPTION_BRAND_ID, '' ),
				),
				'import'  => array(
					'label' => __( 'Import articles enabled', 'hoolaha' ),
					'value' => $this->status->articles_enabled() ? $yes : $no,
				),
				'share'   => array(
					'label' => __( 'Share posts enabled', 'hoolaha' ),
					'value' => $this->status->share_enabled() ? $yes : $no,
				),
				'host'    => array(
					'label' => __( 'API host', 'hoolaha' ),
					'value' => $host,
				),
				'api_key' => array(
					'label'   => __( 'API key', 'hoolaha' ),
					'value'   => $this->masked( $key ),
					'private' => true,
				),
			),
		);
		return $info;
	}

	/**
	 * Last four characters only, and only of a key long enough to stay secret.
	 *
	 * @param string $key API key or ''.
	 */
	private function masked( string $key ): string {
		if ( '' === $key ) {
			return __( 'Not set', 'hoolaha' );
		}
		return strlen( $key ) < 16 ? '****' : '****' . substr( $key, -4 );
	}
}
