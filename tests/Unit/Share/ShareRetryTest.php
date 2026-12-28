<?php
/**
 * Tests for the retry action.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Share;

use Brain\Monkey\Functions;
use Hoolaha\Data;
use Hoolaha\Share\Share_Result;
use Hoolaha\Share\Share_Retry;

require_once __DIR__ . '/ShareTestCase.php';

final class ShareRetryTest extends ShareTestCase {

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	private function failed( string $status, array $channels ): void {
		Share_Result::put( 7, $status, $channels, '', 2, 'hp-1' );
	}

	public function test_nonce_failure_stops_before_anything_is_queued(): void {
		$_POST['post_id'] = '7';
		Functions\expect( 'check_admin_referer' )->once()->with( 'hoolaha_share_retry_7' )->andThrow( new \RuntimeException( 'nonce' ) );
		$this->expectException( \RuntimeException::class );
		try {
			( new Share_Retry( $this->connected() ) )->handle();
		} finally {
			$this->assertSame( array(), $this->scheduled );
		}
	}

	public function test_missing_capability_dies_with_403(): void {
		$_POST['post_id'] = '7';
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => 'publish_posts' !== $cap );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'died' ) );
		$this->expectExceptionMessage( 'died' );
		( new Share_Retry( $this->connected() ) )->handle();
	}

	public function test_missing_edit_capability_dies_with_403(): void {
		$_POST['post_id'] = '7';
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => 'edit_post' !== $cap );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'died' ) );
		$this->expectExceptionMessage( 'died' );
		( new Share_Retry( $this->connected() ) )->handle();
	}

	public function test_hostile_post_id_is_rejected(): void {
		$_POST['post_id'] = array( '7' );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'died' ) );
		$this->expectExceptionMessage( 'died' );
		( new Share_Retry( $this->connected() ) )->handle();
	}

	public function test_retry_keeps_outcomes_and_takes_a_new_revision(): void {
		$this->stub_post( 7 );
		$this->failed( Share_Result::PARTIAL, array( $this->outcome( 'linkedin', 'posted' ), $this->outcome( 'x', 'failed' ) ) );

		$this->assertTrue( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );

		$result = Share_Result::get( 7 );
		$this->assertSame( Share_Result::SCHEDULED, $result['status'] );
		$this->assertSame( array( 'linkedin', 'x' ), array_column( $result['channels'], 'platform' ), 'earlier outcomes stay for the panel' );
		$this->assertSame( 2, Share_Result::rev( 7 ) );
		$this->assertSame( 'hp-1', $result['post_id'] );
		$this->assertCount( 1, $this->scheduled );
	}

	public function test_share_again_after_success_sends_every_channel(): void {
		$this->stub_post( 7 );
		$this->failed( Share_Result::POSTED, array( $this->outcome( 'linkedin', 'posted' ) ) );
		$this->assertTrue( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
		$this->assertSame( array(), Share_Result::get( 7 )['channels'] );
	}

	public function test_whole_call_failure_retries_everything(): void {
		$this->stub_post( 7 );
		$this->failed( Share_Result::FAILED, array() );
		$this->assertTrue( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
	}

	public function test_only_skipped_channels_is_not_resent(): void {
		$this->stub_post( 7 );
		$this->failed( Share_Result::PARTIAL, array( $this->outcome( 'linkedin', 'posted' ), $this->outcome( 'x', 'skipped' ) ) );
		$this->assertFalse( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_in_flight_post_cannot_be_queued_twice(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$this->assertFalse( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
		$this->assertFalse( ( new Share_Retry( $this->connected() ) )->retry( 8 ) );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_unpublished_or_disconnected_cannot_retry(): void {
		$this->stub_post( 7, array( 'status' => 'draft' ) );
		$this->failed( Share_Result::FAILED, array() );
		$this->assertFalse( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
		$this->stub_post( 7 );
		$this->assertFalse( ( new Share_Retry( $this->connected( false ) ) )->retry( 7 ) );
		$this->assertSame( array(), $this->scheduled );
		$this->assertSame( 1, Share_Result::rev( 7 ) );
	}

	public function test_a_waiting_share_that_never_ran_can_be_retried_after_a_while(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$this->meta[7][ \Hoolaha\Data::META_SHARE_RESULT ]['updated_at'] = time() - 7300;
		$this->assertTrue( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
	}

	public function test_a_dropped_channel_can_be_retried_once_it_is_connected_again(): void {
		$this->stub_post( 7 );
		$this->failed( Share_Result::FAILED, array( $this->outcome( 'x', 'skipped', Share_Result::CHANNEL_GONE ) ) );
		$this->assertTrue( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
	}

	public function test_a_waiting_share_is_not_lost_before_its_chosen_time(): void {
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$this->meta[7][ Data::META_SHARE_RESULT ]['updated_at'] = time() - 7300;
		$this->assertTrue( Share_Retry::offers_retry( Share_Result::get( 7 ) ) );
		$this->assertFalse( Share_Retry::offers_retry( Share_Result::get( 7 ), time() + 3600 ) );
	}

	public function test_retry_honours_the_chosen_share_time(): void {
		$this->stub_post( 7 );
		$this->failed( Share_Result::FAILED, array() );
		$this->meta[7][ Data::META_SHARE_AT ] = time() + 3600;
		$this->assertTrue( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
		$this->assertSame( time() + 3600, $this->scheduled[0][0] );
	}

	public function test_offers_no_retry_when_nothing_can_be_resent(): void {
		Share_Result::put( 7, Share_Result::PARTIAL, array( $this->outcome( 'x', 'skipped' ) ) );
		$this->assertFalse( Share_Retry::offers_retry( Share_Result::get( 7 ) ) );
	}

	public function test_share_again_is_refused_when_sharing_is_off_for_the_post(): void {
		$this->stub_post( 7 );
		$this->failed( Share_Result::POSTED, array( $this->outcome( 'linkedin', 'posted' ) ) );
		$this->meta[7][ Data::META_SHARE_ENABLED ] = '0';
		$this->assertFalse( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
		$this->assertSame( 'linkedin', Share_Result::get( 7 )['channels'][0]['platform'], 'the posted record stays' );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_the_button_test_is_false_for_every_case_the_handler_refuses(): void {
		$this->stub_post( 7 );
		$this->assertFalse( Share_Retry::can_retry( 7, $this->connected() ), 'no result' );
		$this->failed( Share_Result::FAILED, array() );
		$this->assertTrue( Share_Retry::can_retry( 7, $this->connected() ) );
		$this->assertFalse( Share_Retry::can_retry( 7, $this->connected( false ) ), 'not connected' );
		$this->meta[7][ Data::META_SHARE_ENABLED ] = '0';
		$this->assertFalse( Share_Retry::can_retry( 7, $this->connected() ), 'sharing off for the post' );
		unset( $this->meta[7][ Data::META_SHARE_ENABLED ] );
		$this->stub_post( 7, array( 'type' => 'page' ) );
		$this->assertFalse( Share_Retry::can_retry( 7, $this->connected() ), 'type not allowed' );
	}

	public function test_retry_drops_a_lost_job_still_queued_for_the_post(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$this->meta[7][ Data::META_SHARE_RESULT ]['updated_at'] = time() - 7300;
		$this->assertTrue( ( new Share_Retry( $this->connected() ) )->retry( 7 ) );
		$this->assertSame( array( array( Data::CRON_SHARE, array( 7 ) ) ), $this->cleared );
	}
}
