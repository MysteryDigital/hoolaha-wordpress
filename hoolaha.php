<?php
/**
 * Plugin Name:       Hoolaha
 * Description:       Connect your WordPress site to Hoolaha.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hoolaha
 * Domain Path:       /languages
 *
 * @package Hoolaha
 */

defined( 'ABSPATH' ) || exit;

define( 'HOOLAHA_VERSION', '0.1.0' );
define( 'HOOLAHA_FILE', __FILE__ );

require_once __DIR__ . '/src/autoload.php';

// Created once, not autoloaded: the secret should not load on every request.
register_activation_hook(
	__FILE__,
	static function () {
		add_option( Hoolaha\Data::OPTION_API_KEY, '', '', false );
	}
);

// Nothing runs at load; hooks are registered once all plugins are loaded.
add_action( 'plugins_loaded', array( new Hoolaha\Plugin(), 'init' ) );
