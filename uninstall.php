<?php
/**
 * Removes plugin data on uninstall.
 *
 * @package Hoolaha
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// shortcut: single-site only, loop over sites when adding multisite support.
delete_option( 'hoolaha_api_key' );
