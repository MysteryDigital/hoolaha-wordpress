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

global $wpdb;

$hoolaha_clean_site = static function () use ( $wpdb ): void {
	foreach ( Hoolaha\Data::options() as $hoolaha_option ) {
		delete_option( $hoolaha_option );
	}
	foreach ( Hoolaha\Data::post_meta() as $hoolaha_meta_key ) {
		delete_post_meta_by_key( $hoolaha_meta_key );
	}
	wp_unschedule_hook( Hoolaha\Data::CRON_SHARE );
	wp_unschedule_hook( Hoolaha\Data::CRON_AUTO_IMPORT );
	// Transient and import lock names carry a user ID or a brand hash, so they cannot be listed in Data (a crashed import leaves its lock behind).
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_hoolaha\\_%' OR option_name LIKE '\\_transient\\_timeout\\_hoolaha\\_%' OR option_name LIKE 'hoolaha\\_import\\_lock\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed string, no input.
};

if ( is_multisite() ) {
	$hoolaha_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $hoolaha_sites as $hoolaha_site ) {
		switch_to_blog( (int) $hoolaha_site );
		$hoolaha_clean_site();
		restore_current_blog();
	}
} else {
	$hoolaha_clean_site();
}
