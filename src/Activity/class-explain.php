<?php
/**
 * Plain-language explanations of everything that can go wrong (stories F1 to F3, F8).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Activity;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that words a problem for a site owner who is not technical: the health panel, the log
 * and the bug report all read from here. The code is the cause's own name and stays the same in every language.
 *
 * @phpstan-type Cause array{code: string, level: string, title: string, cause: string, fix: string, short: string}
 */
final class Explain {

	public const OK      = 'ok';
	public const WARNING = 'warning';
	public const PROBLEM = 'problem';

	private const TITLE_LENGTH = 60;

	/**
	 * Every cause code, in display order.
	 *
	 * @return list<string>
	 */
	public static function codes(): array {
		return array_keys( self::table() );
	}

	/**
	 * One cause. An unknown code gets the generic "something went wrong".
	 *
	 * @param string $code Cause code.
	 * @return Cause
	 */
	public static function get( string $code ): array {
		$table = self::table();
		$code  = isset( $table[ $code ] ) ? $code : 'unknown';
		return array_merge( array( 'code' => $code ), $table[ $code ] );
	}

	/**
	 * Full log sentence: what was being done, the likely cause, what to do.
	 *
	 * @param string $subject What failed, for example: Sharing "My post" to LinkedIn failed.
	 * @param string $code    Cause code.
	 */
	public static function sentence( string $subject, string $code ): string {
		$cause = self::get( $code );
		/* translators: 1: what failed, 2: the likely cause, 3: what to do. */
		return sprintf( __( '%1$s: %2$s. %3$s', 'hoolaha' ), $subject, $cause['short'], $cause['fix'] );
	}

	/**
	 * Visible name of a level. Never colour alone.
	 *
	 * @param string $level ok, warning or problem.
	 */
	public static function level_label( string $level ): string {
		return match ( $level ) {
			self::PROBLEM => __( 'Problem', 'hoolaha' ),
			self::WARNING => __( 'Warning', 'hoolaha' ),
			default       => __( 'OK', 'hoolaha' ),
		};
	}

	/**
	 * A post or article title for a message: plain text and short, so no content leaks into the log.
	 *
	 * @param string $title Raw title.
	 */
	public static function clip( string $title ): string {
		$title = trim( sanitize_text_field( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ) );
		return mb_strlen( $title ) > self::TITLE_LENGTH ? mb_substr( $title, 0, self::TITLE_LENGTH - 1 ) . '…' : $title;
	}

	/**
	 * Level, title, cause, fix and the clause the log puts after "failed:". Built per call, so the site language applies.
	 *
	 * @return array<string, array{level: string, title: string, cause: string, fix: string, short: string}>
	 */
	private static function table(): array {
		return array(
			// What Hoolaha answered (Api_Exception reasons).
			'unauthorized'                => array(
				'level' => self::PROBLEM,
				'title' => __( 'Hoolaha does not accept your connection key', 'hoolaha' ),
				'cause' => __( 'The key was most likely deleted or replaced in Hoolaha, copied with a mistake, or it does not allow this feature.', 'hoolaha' ),
				'fix'   => __( 'Create a new key at hoolaha.net, paste it under Settings > Hoolaha in WordPress and press Save.', 'hoolaha' ),
				'short' => __( 'Hoolaha did not accept the connection key', 'hoolaha' ),
			),
			'forbidden_scope'             => array(
				'level' => self::PROBLEM,
				'title' => __( 'Hoolaha does not allow this account to do that', 'hoolaha' ),
				'cause' => __( 'The Hoolaha account is most likely paused or suspended.', 'hoolaha' ),
				'fix'   => __( 'Sign in at hoolaha.net and check the account, or contact Hoolaha support.', 'hoolaha' ),
				'short' => __( 'Hoolaha does not allow this account to do that', 'hoolaha' ),
			),
			'not_found'                   => array(
				'level' => self::WARNING,
				'title' => __( 'Hoolaha could not find what the plugin asked for', 'hoolaha' ),
				'cause' => __( 'The article was most likely removed or renamed in Hoolaha after the list was loaded.', 'hoolaha' ),
				'fix'   => __( 'Open Posts > Hoolaha articles to refresh the list and try again.', 'hoolaha' ),
				'short' => __( 'Hoolaha no longer has that item', 'hoolaha' ),
			),
			'rate_limited'                => array(
				'level' => self::WARNING,
				'title' => __( 'Hoolaha asked this site to slow down', 'hoolaha' ),
				'cause' => __( 'Too many requests were sent in a short time, for example by several people at once or by a busy server.', 'hoolaha' ),
				'fix'   => __( 'Wait a few minutes and try again. Nothing else is needed.', 'hoolaha' ),
				'short' => __( 'Hoolaha asked this site to slow down', 'hoolaha' ),
			),
			'quota_exceeded'              => array(
				'level' => self::PROBLEM,
				'title' => __( 'Your Hoolaha plan limit is used up', 'hoolaha' ),
				'cause' => __( 'Your Hoolaha plan includes a fixed number of articles or posts, and that number has been reached.', 'hoolaha' ),
				'fix'   => __( 'Wait for the limit to reset, or upgrade your plan at hoolaha.net.', 'hoolaha' ),
				'short' => __( 'the limit of your Hoolaha plan is used up', 'hoolaha' ),
			),
			'conflict'                    => array(
				'level' => self::WARNING,
				'title' => __( 'Hoolaha saw a clashing request', 'hoolaha' ),
				'cause' => __( 'A similar request was sent earlier with different content, usually because a post was changed while it was being shared.', 'hoolaha' ),
				'fix'   => __( 'Press Retry on the post. If it happens again, send the bug report to support.', 'hoolaha' ),
				'short' => __( 'Hoolaha saw a clashing earlier request', 'hoolaha' ),
			),
			'unreachable'                 => array(
				'level' => self::PROBLEM,
				'title' => __( 'This site cannot reach Hoolaha', 'hoolaha' ),
				'cause' => __( 'Hoolaha may be down for a short time, or your hosting or a security plugin may be blocking the connection.', 'hoolaha' ),
				'fix'   => __( 'Wait a few minutes. If it keeps happening, ask your host to allow outgoing connections to hoolaha.net.', 'hoolaha' ),
				'short' => __( 'Hoolaha could not be reached', 'hoolaha' ),
			),
			'invalid_response'            => array(
				'level' => self::PROBLEM,
				'title' => __( 'Hoolaha sent an answer the plugin cannot read', 'hoolaha' ),
				'cause' => __( 'A security plugin, a proxy or a short problem at Hoolaha most likely changed the answer on its way.', 'hoolaha' ),
				'fix'   => __( 'Try again in a few minutes. If it keeps happening, send the bug report to support.', 'hoolaha' ),
				'short' => __( 'Hoolaha sent an answer the plugin could not read', 'hoolaha' ),
			),
			'rejected'                    => array(
				'level' => self::PROBLEM,
				'title' => __( 'Hoolaha refused the request', 'hoolaha' ),
				'cause' => __( 'Hoolaha did not accept what was sent, for example because the brand ID is wrong.', 'hoolaha' ),
				'fix'   => __( 'Check the brand ID under Settings > Hoolaha and try again.', 'hoolaha' ),
				'short' => __( 'Hoolaha refused the request', 'hoolaha' ),
			),
			'unknown'                     => array(
				'level' => self::PROBLEM,
				'title' => __( 'Something went wrong', 'hoolaha' ),
				'cause' => __( 'The plugin hit a problem it does not recognise.', 'hoolaha' ),
				'fix'   => __( 'Try again. If it keeps happening, send the bug report to support.', 'hoolaha' ),
				'short' => __( 'something went wrong', 'hoolaha' ),
			),
			// What the plugin can tell about this site.
			'no_key'                      => array(
				'level' => self::WARNING,
				'title' => __( 'Hoolaha is not connected yet', 'hoolaha' ),
				'cause' => __( 'No connection key is saved on this site, so nothing is imported or shared.', 'hoolaha' ),
				'fix'   => __( 'Create a key at hoolaha.net and paste it under Settings > Hoolaha.', 'hoolaha' ),
				'short' => __( 'this site is not connected to Hoolaha', 'hoolaha' ),
			),
			'scope_missing_import'        => array(
				'level' => self::PROBLEM,
				'title' => __( 'The key cannot import articles', 'hoolaha' ),
				'cause' => __( 'The key was created without permission to read articles.', 'hoolaha' ),
				'fix'   => __( 'Create a new key at hoolaha.net that allows articles and save it under Settings > Hoolaha.', 'hoolaha' ),
				'short' => __( 'the key does not allow importing articles', 'hoolaha' ),
			),
			'scope_missing_share'         => array(
				'level' => self::PROBLEM,
				'title' => __( 'The key cannot share posts', 'hoolaha' ),
				'cause' => __( 'The key was created without permission to publish posts.', 'hoolaha' ),
				'fix'   => __( 'Create a new key at hoolaha.net that allows publishing and save it under Settings > Hoolaha.', 'hoolaha' ),
				'short' => __( 'the key does not allow sharing posts', 'hoolaha' ),
			),
			'brand_missing'               => array(
				'level' => self::PROBLEM,
				'title' => __( 'No brand is chosen', 'hoolaha' ),
				'cause' => __( 'Hoolaha needs to know which brand to import from and share to, and no brand ID is saved.', 'hoolaha' ),
				'fix'   => __( 'Paste your brand ID under Settings > Hoolaha and press Save.', 'hoolaha' ),
				'short' => __( 'no brand ID is saved', 'hoolaha' ),
			),
			'channel_no_longer_connected' => array(
				'level' => self::PROBLEM,
				'title' => __( 'A social channel was disconnected', 'hoolaha' ),
				'cause' => __( 'The channel was disconnected in Hoolaha after you chose it, or its login expired.', 'hoolaha' ),
				'fix'   => __( 'Reconnect it at hoolaha.net, then press Retry.', 'hoolaha' ),
				'short' => __( 'the channel was disconnected in Hoolaha', 'hoolaha' ),
			),
			'channel_skipped'             => array(
				'level' => self::WARNING,
				'title' => __( 'Hoolaha skipped a channel', 'hoolaha' ),
				'cause' => __( 'The channel is most likely not included in your Hoolaha plan, or it is not supported yet.', 'hoolaha' ),
				'fix'   => __( 'Check your plan and your connected channels at hoolaha.net.', 'hoolaha' ),
				'short' => __( 'Hoolaha skipped the channel', 'hoolaha' ),
			),
			'share_failed'                => array(
				'level' => self::PROBLEM,
				'title' => __( 'A social network did not accept the post', 'hoolaha' ),
				'cause' => __( 'The network refused the post, for example because it was too long, or the login of the channel expired.', 'hoolaha' ),
				'fix'   => __( 'Check the channel at hoolaha.net, then press Retry on the post.', 'hoolaha' ),
				'short' => __( 'the channel did not accept the post', 'hoolaha' ),
			),
			'share_cap_reached'           => array(
				'level' => self::WARNING,
				'title' => __( 'The sharing limit is reached', 'hoolaha' ),
				'cause' => __( 'Your Hoolaha plan allows a fixed number of shared posts, and it is used up for now.', 'hoolaha' ),
				'fix'   => __( 'Wait for the limit to reset or upgrade your plan at hoolaha.net, then press Retry.', 'hoolaha' ),
				'short' => __( 'the sharing limit of your plan is reached', 'hoolaha' ),
			),
			'not_shareable'               => array(
				'level' => self::WARNING,
				'title' => __( 'A post can no longer be shared', 'hoolaha' ),
				'cause' => __( 'The post was changed after sharing was queued, for example unpublished, made private, or sharing was switched off for it.', 'hoolaha' ),
				'fix'   => __( 'Publish the post again or switch sharing back on in the Hoolaha box of the post.', 'hoolaha' ),
				'short' => __( 'the post can no longer be shared', 'hoolaha' ),
			),
			'approval_waiting'            => array(
				'level' => self::WARNING,
				'title' => __( 'A share is waiting for your approval', 'hoolaha' ),
				'cause' => __( 'This site is set to ask for approval before posts go to social channels.', 'hoolaha' ),
				'fix'   => __( 'Open the post and press Approve and share.', 'hoolaha' ),
				'short' => __( 'it is waiting for your approval', 'hoolaha' ),
			),
			'cover_failed'                => array(
				'level' => self::WARNING,
				'title' => __( 'A cover image could not be added', 'hoolaha' ),
				'cause' => __( 'The image address was refused or not reachable, or the file was too big or not a picture.', 'hoolaha' ),
				'fix'   => __( 'The post was still created. Add a featured image yourself from the media library.', 'hoolaha' ),
				'short' => __( 'its cover image could not be added', 'hoolaha' ),
			),
			'save_failed'                 => array(
				'level' => self::PROBLEM,
				'title' => __( 'WordPress could not save a post', 'hoolaha' ),
				'cause' => __( 'WordPress refused to create the post, often because the database is full or another plugin stopped it.', 'hoolaha' ),
				'fix'   => __( 'Ask your host to check the free space of the database, then try again.', 'hoolaha' ),
				'short' => __( 'WordPress could not save the post', 'hoolaha' ),
			),
			// How the site runs.
			'cron_disabled'               => array(
				'level' => self::WARNING,
				'title' => __( 'WordPress background tasks are turned off', 'hoolaha' ),
				'cause' => __( 'This site has DISABLE_WP_CRON switched on, so shares and automatic imports only run if a real cron job on your server calls wp-cron.php.', 'hoolaha' ),
				'fix'   => __( 'Ask your host to run wp-cron.php every few minutes, or remove that setting from wp-config.php.', 'hoolaha' ),
				'short' => __( 'background tasks are turned off', 'hoolaha' ),
			),
			'cron_overdue'                => array(
				'level' => self::PROBLEM,
				'title' => __( 'Hoolaha tasks are running late', 'hoolaha' ),
				'cause' => __( 'A task should have started more than 15 minutes ago. WordPress only runs tasks when someone visits the site or a real cron job calls it.', 'hoolaha' ),
				'fix'   => __( 'Visit the front page of your site. If tasks stay late, ask your host to run wp-cron.php every few minutes.', 'hoolaha' ),
				'short' => __( 'background tasks are running late', 'hoolaha' ),
			),
			'job_stuck'                   => array(
				'level' => self::PROBLEM,
				'title' => __( 'A share has been waiting for hours', 'hoolaha' ),
				'cause' => __( 'The background task that sends the share never ran, usually because background tasks are off or blocked.', 'hoolaha' ),
				'fix'   => __( 'Open the post and press Retry. If it stays stuck, check that WordPress background tasks run.', 'hoolaha' ),
				'short' => __( 'it has been waiting for hours', 'hoolaha' ),
			),
			'outbound_blocked'            => array(
				'level' => self::PROBLEM,
				'title' => __( 'This site blocks outgoing connections', 'hoolaha' ),
				'cause' => __( 'A setting in wp-config.php (WP_HTTP_BLOCK_EXTERNAL) stops WordPress from calling other sites, and hoolaha.net is not on the allowed list.', 'hoolaha' ),
				'fix'   => __( 'Add hoolaha.net to WP_ACCESSIBLE_HOSTS in wp-config.php, or ask your host to do it.', 'hoolaha' ),
				'short' => __( 'this site blocks connections to Hoolaha', 'hoolaha' ),
			),
		);
	}
}
