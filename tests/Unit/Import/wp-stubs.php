<?php
/**
 * Minimal WP_Error and constants for the Import tests (the Api tests define a thinner WP_Error only when none exists).
 *
 * @package Hoolaha
 */

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile,WordPress.NamingConventions.PrefixAllGlobals -- Test double for a WordPress core class.
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress core constant.
}
