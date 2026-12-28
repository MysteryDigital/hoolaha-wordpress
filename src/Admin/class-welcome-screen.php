<?php
/**
 * Disconnected state of the settings page: what the plugin does and how to start.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Admin;

use Hoolaha\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Welcome content (A1, A2).
 */
class Welcome_Screen {

	/**
	 * Print the welcome block.
	 */
	public function render(): void {
		echo '<h2>' . esc_html__( 'Welcome to Hoolaha', 'hoolaha' ) . '</h2>';
		echo '<p>' . esc_html__( 'Import articles written by the Hoolaha article factory as drafts, and share your published posts to your social channels. Hoolaha has a free plan.', 'hoolaha' ) . '</p>';
		echo '<ol><li>' . esc_html__( 'Create a free Hoolaha account.', 'hoolaha' ) . '</li>';
		echo '<li>' . esc_html__( 'Create an API key. Give it the articlefactory scope to import articles and the publish scope to share posts.', 'hoolaha' ) . '</li>';
		echo '<li>' . esc_html__( 'Paste the key and your brand ID below.', 'hoolaha' ) . '</li></ol>';
		printf(
			'<p><a class="button button-primary" href="%1$s" target="_blank" rel="noopener">%2$s</a> <a class="button" href="%3$s" target="_blank" rel="noopener">%4$s</a></p>',
			esc_url( Urls::signup() ),
			esc_html__( 'Create free Hoolaha account', 'hoolaha' ),
			esc_url( Urls::api_keys() ),
			esc_html__( 'I have an account: create an API key', 'hoolaha' )
		);
	}
}
