<?php
/**
 * Tools > Hoolaha activity: health, log and the bug report to copy (stories C13, F1 to F7).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Activity;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only. Prints what Diagnostics, Log and Bug_Report return, escaped. Nothing on this screen sends anything:
 * the only form is the one that clears the log.
 *
 * @phpstan-import-type Entry from Log
 */
class Log_Screen {

	public const SLUG   = 'hoolaha-activity';
	private const CLEAR = 'hoolaha_clear_log';

	/**
	 * Store dependencies.
	 *
	 * @param Diagnostics $diagnostics Current findings.
	 * @param Bug_Report  $report      The report text.
	 */
	public function __construct( private Diagnostics $diagnostics, private Bug_Report $report ) {}

	/** Address of the screen. */
	public static function url(): string {
		return admin_url( 'tools.php?page=' . self::SLUG );
	}

	/** Register admin hooks. */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::CLEAR, array( $this, 'handle_clear' ) );
	}

	/** Submenu of Tools. */
	public function add_page(): void {
		add_submenu_page( 'tools.php', __( 'Hoolaha activity', 'hoolaha' ), __( 'Hoolaha activity', 'hoolaha' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
	}

	/** Empty the log: capability, nonce, and nothing else is touched (F7). */
	public function handle_clear(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::CLEAR );
		Log::clear();
		wp_safe_redirect( add_query_arg( 'hoolaha_notice', 'cleared', self::url() ) );
		exit;
	}

	/** Print the screen. */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'hoolaha' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap hoolaha-admin"><h1>' . esc_html__( 'Hoolaha activity', 'hoolaha' ) . '</h1>';
		// A fixed word from the query, never printed back.
		if ( isset( $_GET['hoolaha_notice'] ) && 'cleared' === $_GET['hoolaha_notice'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message selector.
			echo '<div class="notice notice-info is-dismissible" role="status"><p>' . esc_html__( 'The log was cleared.', 'hoolaha' ) . '</p></div>';
		}
		echo '<div class="hoolaha-card">';
		$this->render_health();
		echo '</div><div class="hoolaha-card">';
		$entries = Log::recent( 100 );
		$this->render_log( $entries );
		if ( array() !== $entries ) {
			$this->render_clear();
		}
		echo '</div><div class="hoolaha-card">';
		$this->render_report();
		echo '</div></div>';
	}

	/** The health panel: one status line, or one card per finding. */
	private function render_health(): void {
		echo '<h2>' . esc_html__( 'Hoolaha health', 'hoolaha' ) . '</h2>';
		$findings = $this->diagnostics->findings();
		if ( array() === $findings ) {
			echo '<p role="status">' . esc_html__( 'Everything looks fine. No problem was found.', 'hoolaha' ) . '</p>';
			return;
		}
		echo '<p role="status">' . esc_html( sprintf( /* translators: %d: number of findings. */ _n( '%d thing needs your attention.', '%d things need your attention.', count( $findings ), 'hoolaha' ), count( $findings ) ) ) . '</p>';
		foreach ( $findings as $finding ) {
			echo '<div class="hoolaha-finding hoolaha-finding--' . esc_attr( $finding['level'] ) . '"><h3>' . esc_html( $finding['title'] ) . '</h3>';
			echo '<p><span class="hoolaha-pill hoolaha-pill--' . esc_attr( $finding['level'] ) . '">' . esc_html( Explain::level_label( $finding['level'] ) ) . '</span> ' . esc_html__( 'Problem code:', 'hoolaha' ) . ' <code>' . esc_html( $finding['code'] ) . '</code></p>';
			echo '<p><strong>' . esc_html__( 'Why this happens', 'hoolaha' ) . '</strong><br />' . esc_html( $finding['cause'] ) . '</p>';
			echo '<p><strong>' . esc_html__( 'What to do', 'hoolaha' ) . '</strong><br />' . esc_html( $finding['fix'] ) . '</p></div>';
		}
	}

	/**
	 * The log table.
	 *
	 * @phpstan-param list<Entry> $entries
	 * @param array $entries Newest first.
	 */
	private function render_log( array $entries ): void {
		echo '<h2>' . esc_html__( 'What happened', 'hoolaha' ) . '</h2>';
		if ( array() === $entries ) {
			echo '<p>' . esc_html__( 'Nothing has been imported or shared yet. Imports and shares appear here.', 'hoolaha' ) . '</p>';
			return;
		}
		echo '<div class="hoolaha-table" role="region" tabindex="0" aria-label="' . esc_attr__( 'Hoolaha imports and shares', 'hoolaha' ) . '"><table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Hoolaha imports and shares', 'hoolaha' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'When', 'hoolaha' ) . '</th><th scope="col">' . esc_html__( 'Result', 'hoolaha' ) . '</th><th scope="col">' . esc_html__( 'What happened', 'hoolaha' ) . '</th><th scope="col">' . esc_html__( 'Problem code', 'hoolaha' ) . '</th></tr></thead><tbody>';
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $entries as $entry ) {
			echo '<tr><td>' . esc_html( (string) wp_date( $format, $entry['time'] ) ) . '</td>';
			echo '<td><span class="hoolaha-pill hoolaha-pill--' . esc_attr( $entry['level'] ) . '">' . esc_html( Explain::level_label( $entry['level'] ) ) . '</span></td>';
			echo '<td>' . esc_html( $entry['message'] ) . '</td>';
			echo '<td>' . ( '' === $entry['code'] ? '' : '<code>' . esc_html( $entry['code'] ) . '</code>' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/** The report in a read-only box. No button sends it (F5). */
	private function render_report(): void {
		echo '<h2>' . esc_html__( 'Bug report', 'hoolaha' ) . '</h2><details><summary>' . esc_html__( 'Show the bug report for support', 'hoolaha' ) . '</summary>';
		echo '<p>' . esc_html__( 'The report lists the versions of WordPress and PHP, the state of the connection, your non-secret Hoolaha settings, the Hoolaha tasks that are scheduled, the folder names of your active plugins, the problems found above and the latest log lines. It never contains your API key, email addresses or your site address. Nothing is sent anywhere. It is only text on this page.', 'hoolaha' ) . '</p>';
		echo '<p><label for="hoolaha-bug-report">' . esc_html__( 'Bug report text', 'hoolaha' ) . '</label><br />';
		echo '<textarea id="hoolaha-bug-report" class="large-text code" rows="20" readonly onfocus="this.select()">' . esc_textarea( $this->report->build() ) . '</textarea></p>';
		echo '<p>' . esc_html__( 'If support asks for it, click the box, copy all the text and paste it into your message to support.', 'hoolaha' ) . '</p></details>';
	}

	/** The one button: empty the log. */
	private function render_clear(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hoolaha-inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::CLEAR ) . '" />';
		wp_nonce_field( self::CLEAR );
		submit_button( __( 'Clear log', 'hoolaha' ), 'secondary', '', false );
		echo '</form>';
	}
}
