<?php
/**
 * Bootstrap for lexlegis laws: loads the plugin autoloader and the WordPress shims.
 *
 * @package Hoolaha
 */

define( 'ABSPATH', __DIR__ . '/' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/src/autoload.php';

foreach ( glob( __DIR__ . '/Support/shims/*.php' ) as $hoolaha_shim ) {
	require_once $hoolaha_shim;
}
