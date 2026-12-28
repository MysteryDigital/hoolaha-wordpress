<?php
/**
 * Minimal WP_Post for unit tests that cannot load WordPress.
 *
 * @package Hoolaha
 */

if ( ! class_exists( 'WP_Post' ) ) {
	// phpcs:ignore -- Test double for a WordPress core class.
	class WP_Post {
		/** @var int */
		public $ID = 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
	}
}
