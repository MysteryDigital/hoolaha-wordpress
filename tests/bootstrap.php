<?php
/**
 * PHPUnit bootstrap. Unit tests run without WordPress; Brain Monkey fakes its functions.
 *
 * @package Hoolaha
 */

define( 'ABSPATH', __DIR__ . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress core constant, faked for unit tests.

// WordPress constants the code uses.
define( 'MINUTE_IN_SECONDS', 60 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
define( 'HOUR_IN_SECONDS', 3600 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
define( 'DAY_IN_SECONDS', 86400 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
define( 'MB_IN_BYTES', 1048576 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/src/autoload.php';
