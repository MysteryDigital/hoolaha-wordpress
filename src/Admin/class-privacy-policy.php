<?php
/**
 * Suggested privacy policy text (story E12).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Admin;

use Hoolaha\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Shown in Settings > Privacy > Policy Guide. Static text: nothing from Hoolaha or the database goes into it.
 */
class Privacy_Policy {

	/** Register hooks. */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'add_content' ) );
	}

	/** Hand the text to WordPress. */
	public function add_content(): void {
		$host  = (string) wp_parse_url( Urls::home(), PHP_URL_HOST );
		$text  = '<h2>' . esc_html__( 'Hoolaha', 'hoolaha' ) . '</h2>';
		$text .= '<p>' . sprintf(
			/* translators: %s: Hoolaha host name. */
			esc_html__( 'This site can connect to Hoolaha (%s), a service that writes articles and publishes posts to social networks. Nothing is sent to Hoolaha until an administrator saves an API key.', 'hoolaha' ),
			esc_html( $host )
		) . '</p>';
		$text .= '<p>' . esc_html__( 'Once connected, every request to Hoolaha carries the API key. Saving the key, or pressing "Check again", asks Hoolaha whether the key works. Opening the list of Hoolaha articles asks Hoolaha for the articles of the brand and for the monthly quota, and importing an article requests that article and its cover image. If automatic import is turned on, this site also asks Hoolaha for new articles every hour in the background, without anyone opening a page.', 'hoolaha' ) . '</p>';
		$text .= '<p>' . esc_html__( 'When a post is published for the first time with sharing turned on, its title, excerpt (or the caption written for sharing) and its public link are sent to Hoolaha so that it can post them to the chosen social channels. Drafts, private and password-protected posts are never sent. No data about visitors or commenters is sent.', 'hoolaha' ) . '</p>';
		$text .= '<p>' . sprintf(
			/* translators: %s: link to the Hoolaha privacy policy. */
			esc_html__( 'How Hoolaha handles this data: %s', 'hoolaha' ),
			'<a href="' . esc_url( Urls::privacy() ) . '">' . esc_html( Urls::privacy() ) . '</a>'
		) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Parts are escaped above.

		wp_add_privacy_policy_content( __( 'Hoolaha', 'hoolaha' ), $text );
	}
}
