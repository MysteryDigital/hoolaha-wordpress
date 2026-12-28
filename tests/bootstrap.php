<?php
/**
 * PHPUnit bootstrap. Unit tests run without WordPress; Brain Monkey fakes its functions.
 *
 * @package Hoolaha
 */

define( 'ABSPATH', __DIR__ . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress core constant, faked for unit tests.

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
