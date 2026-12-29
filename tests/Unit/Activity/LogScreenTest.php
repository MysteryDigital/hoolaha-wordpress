<?php
/**
 * Tests for Log_Screen.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Activity;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Activity\Bug_Report;
use Hoolaha\Activity\Diagnostics;
use Hoolaha\Activity\Log_Screen;
use Hoolaha\Data;
use PHPUnit\Framework\TestCase;

final class LogScreenTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array();
		unset( $_GET['hoolaha_notice'] );
		Functions\stubs(
			array(
				'esc_html'            => static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ),
				'esc_textarea'        => static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ),
				'esc_attr'            => static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ),
				'esc_url'             => static fn( $v ) => $v,
				'esc_html__'          => static fn( $v ) => $v,
				'esc_attr__'          => static fn( $v ) => $v,
				'__'                  => static fn( $v ) => $v,
				'_n'                  => static fn( $one, $many, $n ) => 1 === $n ? $one : $many,
				'sanitize_text_field' => static fn( $v ) => trim( (string) preg_replace( '/<[^>]*>/', '', (string) $v ) ),
				'admin_url'           => static fn( $p = '' ) => 'https://example.test/wp-admin/' . $p,
				'wp_date'             => static fn( $f, $t ) => 'T' . $t,
				'wp_nonce_field'      => static function ( $action ) {
					echo '<input type="hidden" name="_wpnonce" value="n-' . $action . '" />'; // phpcs:ignore WordPress.Security.EscapeOutput -- Test stub.
				},
				'submit_button'       => static function ( $text ) {
					echo '<button type="submit">' . $text . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Test stub.
				},
			)
		);
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? ( 'date_format' === $name || 'time_format' === $name ? 'Y' : $default ) );
	}

	protected function tearDown(): void {
		unset( $_GET['hoolaha_notice'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param list<array<string, string>> $findings Findings.
	 */
	private function screen( array $findings = array(), string $report = 'REPORT' ): Log_Screen {
		$diagnostics = $this->createStub( Diagnostics::class );
		$diagnostics->method( 'findings' )->willReturn( $findings );
		$bug = $this->createStub( Bug_Report::class );
		$bug->method( 'build' )->willReturn( $report );
		return new Log_Screen( $diagnostics, $bug );
	}

	private function html( Log_Screen $screen ): string {
		Functions\when( 'current_user_can' )->justReturn( true );
		ob_start();
		$screen->render();
		return (string) ob_get_clean();
	}

	public function test_a_healthy_site_gets_one_status_line_and_an_empty_log_message(): void {
		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( '<p role="status">Everything looks fine. No problem was found.</p>', $html );
		$this->assertStringContainsString( 'Nothing has been imported or shared yet', $html );
		$this->assertStringNotContainsString( 'Clear log', $html, 'There is nothing to clear.' );
	}

	public function test_a_finding_is_a_card_with_level_word_why_what_to_do_and_code(): void {
		$html = $this->html(
			$this->screen(
				array(
					array(
						'code'  => 'brand_missing',
						'level' => 'problem',
						'title' => 'No brand is chosen',
						'cause' => 'Because.',
						'fix'   => 'Do this.',
					),
				)
			)
		);
		$this->assertStringContainsString( '1 thing needs your attention.', $html );
		foreach ( array( 'No brand is chosen', '>Problem</span>', 'Why this happens', 'Because.', 'What to do', 'Do this.', '<code>brand_missing</code>' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html );
		}
		$this->assertStringNotContainsString( 'Everything looks fine', $html );
	}

	public function test_hostile_strings_are_escaped_everywhere(): void {
		$evil                                       = '<script>alert(1)</script>';
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array(
			array(
				'time'    => 5,
				'type'    => 'import',
				'message' => $evil,
				'level'   => 'problem',
				'code'    => 'x"><b>',
			),
		);
		$html                                       = $this->html(
			$this->screen(
				array(
					array(
						'code'  => $evil,
						'level' => 'warning',
						'title' => $evil,
						'cause' => $evil,
						'fix'   => $evil,
					),
				),
				$evil . '</textarea><script>x</script>'
			)
		);
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '</textarea><script', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringContainsString( '<th scope="col">', $html );
	}

	public function test_the_log_row_shows_time_a_level_word_the_sentence_and_the_code(): void {
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array(
			array(
				'time'    => 5,
				'type'    => 'share',
				'message' => 'Sharing failed.',
				'level'   => 'warning',
				'code'    => 'unreachable',
			),
		);
		$this->assertStringContainsString( '<tr><td>T5</td><td><span class="hoolaha-pill hoolaha-pill--warning">Warning</span></td><td>Sharing failed.</td><td><code>unreachable</code></td></tr>', $this->html( $this->screen() ) );
	}

	public function test_the_bug_report_is_a_read_only_text_box_that_says_nothing_is_sent_and_nothing_uploads(): void {
		$html = $this->html( $this->screen( array(), "Line 1\nLine 2" ) );
		$this->assertMatchesRegularExpression( '#<details><summary>[^<]+</summary>#', $html );
		$this->assertMatchesRegularExpression( '#<textarea id="hoolaha-bug-report" class="[^"]*" rows="20" readonly onfocus="this\.select\(\)">Line 1\nLine 2</textarea>#', $html );
		$this->assertStringContainsString( 'Nothing is sent anywhere.', $html );
		$this->assertStringContainsString( 'label for="hoolaha-bug-report"', $html );
		$this->assertDoesNotMatchRegularExpression( '/<form/', $html, 'With an empty log the screen has no form at all.' );
		$this->assertDoesNotMatchRegularExpression( '/type="file"|mailto:|wp_mail|fetch\(|XMLHttpRequest/i', $html );
	}

	public function test_the_only_form_clears_the_log_with_a_nonce_and_posts_to_this_site(): void {
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array(
			array(
				'time'    => 5,
				'type'    => 'share',
				'message' => 'm',
				'level'   => 'ok',
				'code'    => '',
			),
		);
		$html                                       = $this->html( $this->screen() );
		$this->assertSame( 1, substr_count( $html, '<form' ) );
		$this->assertStringContainsString( 'action="https://example.test/wp-admin/admin-post.php"', $html );
		$this->assertStringContainsString( 'name="action" value="hoolaha_clear_log"', $html );
		$this->assertStringContainsString( 'value="n-hoolaha_clear_log"', $html );
		$this->assertStringContainsString( 'Clear log', $html );
	}

	public function test_the_screen_and_the_clear_action_refuse_without_the_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )->twice()->andThrow( new \RuntimeException( 'denied' ) );
		Functions\expect( 'check_admin_referer' )->never();
		$this->options[ Data::OPTION_ACTIVITY_LOG ] = array( 'kept' );
		$screen                                     = $this->screen();
		foreach ( array( 'render', 'handle_clear' ) as $method ) {
			try {
				$screen->$method();
				$this->fail( 'must refuse' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'denied', $e->getMessage() );
			}
		}
		$this->assertSame( array( 'kept' ), $this->options[ Data::OPTION_ACTIVITY_LOG ] );
	}

	public function test_clearing_checks_the_nonce_first_and_removes_only_the_log(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->options = array(
			Data::OPTION_ACTIVITY_LOG => array( 'x' ),
			Data::OPTION_API_KEY      => 'k',
		);
		$order         = array();
		Functions\when( 'check_admin_referer' )->alias(
			function ( $action ) use ( &$order ) {
				$order[] = 'nonce:' . $action;
				return 1;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) use ( &$order ) {
				$order[] = 'delete:' . $name;
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'add_query_arg' )->justReturn( 'redirect-url' );
		Functions\expect( 'wp_safe_redirect' )->once()->with( 'redirect-url' )->andThrow( new \RuntimeException( 'redirected' ) );
		try {
			$this->screen()->handle_clear();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
		$this->assertSame( array( 'nonce:hoolaha_clear_log', 'delete:' . Data::OPTION_ACTIVITY_LOG ), $order );
		$this->assertSame( array( Data::OPTION_API_KEY => 'k' ), $this->options );
	}

	public function test_the_cleared_notice_comes_from_a_fixed_word_only(): void {
		$_GET['hoolaha_notice'] = 'cleared';
		$this->assertStringContainsString( 'The log was cleared.', $this->html( $this->screen() ) );
		$_GET['hoolaha_notice'] = '<script>';
		$this->assertStringNotContainsString( 'script', $this->html( $this->screen() ) );
	}
}
