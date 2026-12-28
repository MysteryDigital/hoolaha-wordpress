<?php
/**
 * Tests for saving the meta box.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Share;

use Brain\Monkey\Functions;
use Hoolaha\Data;
use Hoolaha\Share\Share_Job;
use Hoolaha\Share\Share_Meta_Box;
use Hoolaha\Share\Share_Result;
use Hoolaha\Share\Share_Settings;

require_once __DIR__ . '/ShareTestCase.php';

final class ShareMetaBoxTest extends ShareTestCase {

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	private function box(): Share_Meta_Box {
		$status = $this->connected();
		return new Share_Meta_Box( $status, new Share_Settings( $this->fake_api( array() ), $status ) );
	}

	private function allow( bool $nonce = true, bool $can = true ): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( $nonce ? 1 : false );
		Functions\when( 'current_user_can' )->justReturn( $can );
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => strip_tags( $v ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** @param array<string, mixed> $extra */
	private function post( array $extra ): void {
		$_POST = array( 'hoolaha_share_nonce' => 'n' ) + $extra;
	}

	public function test_saves_clean_choices(): void {
		$this->allow();
		$this->post(
			array(
				'hoolaha_share_enabled'   => '1',
				'hoolaha_share_platforms' => array( 'X', 'linkedin', 'evil"><script>' ),
				'hoolaha_share_caption'   => ' Hi <b>there</b> ',
			)
		);
		$this->box()->save( 7 );
		$this->assertSame( '1', $this->meta[7][ Data::META_SHARE_ENABLED ] );
		$this->assertSame( array( 'x', 'linkedin' ), $this->meta[7][ Data::META_SHARE_PLATFORMS ] );
		$this->assertSame( 'Hi there', $this->meta[7][ Share_Job::META_CAPTION ] );
	}

	public function test_unticked_box_switches_sharing_off_and_empty_values_are_removed(): void {
		$this->allow();
		$this->meta[7] = array(
			Data::META_SHARE_PLATFORMS => array( 'x' ),
			Share_Job::META_CAPTION    => 'old',
		);
		$this->post( array() );
		$this->box()->save( 7 );
		$this->assertSame( '0', $this->meta[7][ Data::META_SHARE_ENABLED ] );
		$this->assertArrayNotHasKey( Data::META_SHARE_PLATFORMS, $this->meta[7] );
		$this->assertArrayNotHasKey( Share_Job::META_CAPTION, $this->meta[7] );
	}

	public function test_caption_is_capped(): void {
		$this->allow();
		$this->post( array( 'hoolaha_share_caption' => str_repeat( 'é', 5000 ) ) );
		$this->box()->save( 7 );
		$this->assertSame( 1000, mb_strlen( $this->meta[7][ Share_Job::META_CAPTION ] ) );
	}

	public function test_bad_nonce_saves_nothing(): void {
		$this->allow( false );
		$this->post( array( 'hoolaha_share_enabled' => '1' ) );
		$this->box()->save( 7 );
		$this->assertSame( array(), $this->meta );
	}

	public function test_missing_nonce_saves_nothing(): void {
		$this->allow();
		$_POST = array( 'hoolaha_share_enabled' => '1' );
		$this->box()->save( 7 );
		$this->assertSame( array(), $this->meta );
	}

	public function test_user_who_cannot_edit_the_post_saves_nothing(): void {
		$this->allow( true, false );
		$this->post( array( 'hoolaha_share_enabled' => '1' ) );
		$this->box()->save( 7 );
		$this->assertSame( array(), $this->meta );
	}

	public function test_channel_label_never_shows_hoolaha_text(): void {
		$label = Share_Meta_Box::channel_label(
			array(
				'status'           => 'failed',
				'platform_post_id' => null,
				'reason'           => null,
				'error_message'    => '<script>x</script>',
			)
		); // @phpstan-ignore-line
		$this->assertSame( 'Failed', $label );
	}

	private const FORMAT = 'Y-m-d\TH:i';

	private function save_time( string $raw ): void {
		$this->allow();
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		$this->post( array( 'hoolaha_share_at' => $raw ) );
		$this->box()->save( 7 );
	}

	public function test_a_future_share_time_is_stored_as_a_timestamp_in_the_site_time_zone(): void {
		$at = strtotime( '+2 days' ) - ( strtotime( '+2 days' ) % 60 );
		$this->save_time( gmdate( self::FORMAT, $at ) );
		$this->assertSame( $at, $this->meta[7][ Data::META_SHARE_AT ] );
		$this->assertArrayNotHasKey( Data::META_SHARE_AT_IGNORED, $this->meta[7] );
	}

	/** @return array<string, array{string}> */
	public static function bad_times(): array {
		return array(
			'in the past'  => array( '2001-01-01T10:00' ),
			'not a date'   => array( 'tomorrow' ),
			'rolled over'  => array( '2099-02-31T10:00' ),
			'with seconds' => array( '2099-02-01T10:00:00' ),
			'a script'     => array( '<script>alert(1)</script>' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'bad_times' )]
	public function test_a_past_or_invalid_share_time_is_ignored_with_a_note( string $raw ): void {
		$this->meta[7][ Data::META_SHARE_AT ] = time() + 9999;
		$this->save_time( $raw );
		$this->assertArrayNotHasKey( Data::META_SHARE_AT, $this->meta[7] );
		$this->assertSame( '1', $this->meta[7][ Data::META_SHARE_AT_IGNORED ] );
	}

	public function test_an_empty_share_time_removes_it_and_the_note(): void {
		$this->meta[7] = array(
			Data::META_SHARE_AT         => time() + 9999,
			Data::META_SHARE_AT_IGNORED => '1',
		);
		$this->save_time( '' );
		$this->assertArrayNotHasKey( Data::META_SHARE_AT, $this->meta[7] );
		$this->assertArrayNotHasKey( Data::META_SHARE_AT_IGNORED, $this->meta[7] );
	}

	public function test_saving_again_keeps_a_share_time_that_has_just_passed(): void {
		$past                                 = strtotime( '-1 hour' ) - ( strtotime( '-1 hour' ) % 60 );
		$this->meta[7][ Data::META_SHARE_AT ] = $past;
		$this->save_time( gmdate( self::FORMAT, $past ) );
		$this->assertSame( $past, $this->meta[7][ Data::META_SHARE_AT ] );
		$this->assertArrayNotHasKey( Data::META_SHARE_AT_IGNORED, $this->meta[7] );
	}

	public function test_a_new_share_time_moves_the_waiting_job_and_no_other(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$at = strtotime( '+3 days' ) - ( strtotime( '+3 days' ) % 60 );
		$this->save_time( gmdate( self::FORMAT, $at ) );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( $at, $this->scheduled[0][0] );

		$this->scheduled = array();
		$this->save_time( gmdate( self::FORMAT, $at ) );
		$this->assertSame( array(), $this->scheduled, 'unchanged time leaves the job alone' );
	}

	public function test_clearing_the_share_time_brings_the_waiting_job_back_to_the_delay(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$this->meta[7][ Data::META_SHARE_AT ] = time() + 9999;
		$this->save_time( '' );
		$this->assertCount( 1, $this->scheduled );
		$this->assertEqualsWithDelta( time() + 60, $this->scheduled[0][0], 2 );
	}

	public function test_a_share_time_never_touches_a_share_that_is_not_waiting(): void {
		$this->stub_post( 7 );
		foreach ( array( Share_Result::RETRYING, Share_Result::POSTED, Share_Result::FAILED, Share_Result::AWAITING_APPROVAL ) as $status ) {
			Share_Result::put( 7, $status );
			$this->save_time( gmdate( self::FORMAT, strtotime( '+5 days' ) ) );
			unset( $this->meta[7][ Data::META_SHARE_AT ] );
		}
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_waiting_approval_is_dropped_when_there_is_no_channel_to_share_to(): void {
		$this->allow();
		Share_Result::put( 7, Share_Result::AWAITING_APPROVAL );
		$this->post( array( 'hoolaha_share_platforms' => array( 'x' ) ) ); // Sharing left unticked.
		$this->box()->save( 7 );
		$this->assertFalse( Share_Result::exists( 7 ) );
	}

	public function test_a_waiting_approval_stays_when_a_channel_is_chosen(): void {
		$this->allow();
		Share_Result::put( 7, Share_Result::AWAITING_APPROVAL );
		$this->post(
			array(
				'hoolaha_share_enabled'   => '1',
				'hoolaha_share_platforms' => array( 'x' ),
			)
		);
		$this->box()->save( 7 );
		$this->assertSame( Share_Result::AWAITING_APPROVAL, Share_Result::get( 7 )['status'] );
	}

	/** Output of the box for post 7 as a user who can publish, or not. */
	private function rendered( bool $can_publish = true ): string {
		Functions\stubs(
			array(
				'esc_html__'     => static fn( $v ) => htmlspecialchars( (string) $v ),
				'esc_html'       => static fn( $v ) => htmlspecialchars( (string) $v ),
				'esc_attr'       => static fn( $v ) => htmlspecialchars( (string) $v ),
				'esc_textarea'   => static fn( $v ) => htmlspecialchars( (string) $v ),
				'esc_url'        => static fn( $v ) => (string) $v,
				'admin_url'      => static fn( $v ) => 'admin/' . $v,
				'checked'        => static fn( $c, $cur = true ) => $c === $cur ? ' checked' : '',
				'wp_date'        => static fn( $f, $t ) => gmdate( $f, (int) $t ),
				'wp_nonce_field' => static function ( $action ) {
					echo '[nonce:' . esc_html( $action ) . ']';
				},
			)
		);
		Functions\when( 'current_user_can' )->justReturn( $can_publish );
		$status   = $this->connected();
		$box      = new Share_Meta_Box( $status, new Share_Settings( $this->fake_api( array() ), $status ) );
		$post     = new \WP_Post();
		$post->ID = 7; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		ob_start();
		$box->render( $post );
		$box->footer();
		return (string) ob_get_clean();
	}

	public function test_preview_is_the_text_the_job_sends_escaped(): void {
		$this->stub_post(
			7,
			array(
				'title'   => 'Fish &amp; <i>chips</i>',
				'excerpt' => '',
			)
		);
		$this->options[ Data::OPTION_BRAND_ID ] = self::BRAND;
		$html                                   = $this->rendered();
		$this->assertStringContainsString( '<pre class="hoolaha-share-preview" style="white-space:pre-wrap">' . htmlspecialchars( Share_Job::text( 7 ) ) . '</pre>', $html );
		$this->assertStringContainsString( 'Fish &amp; chips', $html, 'the title is plain text, then escaped for the page' );
		$this->assertStringNotContainsString( '<i>', $html );
	}

	public function test_preview_uses_the_caption_when_there_is_one(): void {
		$this->stub_post( 7 );
		$this->options[ Data::OPTION_BRAND_ID ]   = self::BRAND;
		$this->meta[7][ Share_Job::META_CAPTION ] = 'Read this & now';
		$this->assertStringContainsString( htmlspecialchars( "Read this & now\n\nhttps://example.test/hello/" ), $this->rendered() );
	}

	public function test_a_category_the_settings_do_not_share_shows_a_note_and_no_form_fields(): void {
		$this->stub_post( 7 );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'categories' => array( 5 ) );
		$html = $this->rendered();
		$this->assertStringContainsString( 'do not share posts in the categories', $html );
		$this->assertStringNotContainsString( 'nonce', $html );
		$this->assertStringNotContainsString( '<input', $html );
	}

	public function test_the_share_time_field_shows_the_stored_time_and_the_ignored_note(): void {
		$this->stub_post( 7 );
		$this->meta[7][ Data::META_SHARE_AT ]         = 1893496800;
		$this->meta[7][ Data::META_SHARE_AT_IGNORED ] = '1';
		$html = $this->rendered();
		$this->assertStringContainsString( 'type="datetime-local"', $html );
		$this->assertStringContainsString( 'value="2030-01-01T11:20"', $html );
		$this->assertStringContainsString( 'It was ignored.', $html );
		unset( $this->meta[7][ Data::META_SHARE_AT_IGNORED ] );
		$this->assertStringNotContainsString( 'It was ignored.', $this->rendered() );
	}

	public function test_a_waiting_approval_shows_who_can_approve_and_the_button_only_to_those_who_can(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::AWAITING_APPROVAL );
		$html = $this->rendered();
		$this->assertStringContainsString( 'Waiting for approval', $html );
		$this->assertStringContainsString( 'Anyone who can publish posts', $html );
		$this->assertStringContainsString( 'Approve and share', $html );
		$this->assertStringContainsString( '[nonce:hoolaha_share_approve_7]', $html );
		$this->assertStringContainsString( 'value="hoolaha_share_approve"', $html );

		$html = $this->rendered( false );
		$this->assertStringContainsString( 'Anyone who can publish posts', $html );
		$this->assertStringNotContainsString( 'Approve and share', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_a_waiting_approval_has_no_button_when_the_post_cannot_be_shared(): void {
		$this->stub_post( 7, array( 'status' => 'draft' ) );
		Share_Result::put( 7, Share_Result::AWAITING_APPROVAL );
		$this->assertStringNotContainsString( 'Approve and share', $this->rendered() );
	}

	public function test_share_again_shows_only_when_pressing_it_would_share(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::POSTED, array( $this->outcome( 'linkedin', 'posted' ) ) );
		$html = $this->rendered();
		$this->assertStringContainsString( 'Share again', $html );
		$this->assertStringContainsString( '[nonce:hoolaha_share_retry_7]', $html );

		$this->assertStringNotContainsString( 'Share again', $this->rendered( false ), 'needs publish_posts' );
		$this->meta[7][ Data::META_SHARE_ENABLED ] = '0';
		$html                                      = $this->rendered();
		$this->assertStringNotContainsString( 'Share again', $html, 'sharing is off for the post' );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_retry_shows_for_a_failed_share_and_not_for_one_with_nothing_to_resend(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::FAILED, array( $this->outcome( 'linkedin', 'failed' ) ) );
		$this->assertStringContainsString( '>Retry<', $this->rendered() );
		Share_Result::put( 7, Share_Result::FAILED, array( $this->outcome( 'x', 'skipped', 'plan_restricted' ) ) );
		$this->assertStringNotContainsString( '>Retry<', $this->rendered() );
	}

	public function test_the_box_is_added_only_to_the_post_types_the_settings_share(): void {
		Functions\when( 'get_post_types' )->justReturn(
			array(
				'post'       => 'post',
				'page'       => 'page',
				'attachment' => 'attachment',
			)
		);
		Functions\when( '__' )->returnArg();
		$added = array();
		Functions\when( 'add_meta_box' )->alias(
			function ( $id, $title, $cb, $type ) use ( &$added ) {
				$added[] = $type;
			}
		);
		$this->box()->add();
		$this->assertSame( array( 'post' ), $added );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'post_types' => array( 'page', 'attachment' ) );
		$added                                        = array();
		$this->box()->add();
		$this->assertSame( array( 'page' ), $added );
	}

	public function test_channel_label_of_a_dropped_channel(): void {
		$label = Share_Meta_Box::channel_label( $this->outcome( 'x', 'skipped', Share_Result::CHANNEL_GONE ) ); // @phpstan-ignore-line
		$this->assertSame( 'Skipped, channel no longer connected', $label );
	}
}
