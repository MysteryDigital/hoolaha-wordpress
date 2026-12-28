<?php
/**
 * Removes plugin data on uninstall. Imported posts stay (story E15).
 *
 * @package Hoolaha
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/autoload.php';

// shortcut: single-site only, loop over sites when adding multisite support.
foreach ( Hoolaha\Data::options() as $hoolaha_option ) {
	delete_option( $hoolaha_option );
}
foreach ( Hoolaha\Data::post_meta() as $hoolaha_meta_key ) {
	delete_post_meta_by_key( $hoolaha_meta_key );
}
wp_unschedule_hook( Hoolaha\Data::CRON_SHARE );
