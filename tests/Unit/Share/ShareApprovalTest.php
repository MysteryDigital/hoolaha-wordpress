<?php
/**
 * Tests for approving a share (C10).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Share;

use Brain\Monkey\Functions;
use Hoolaha\Data;
use Hoolaha\Share\Share_Approval;
use Hoolaha\Share\Share_Result;

require_once __DIR__ . '/ShareTestCase.php';

final class ShareApprovalTest extends ShareTestCase {

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	public function test_nonce_failure_stops_before_anything_is_queued(): void {
		$_POST['post_id'] = '7';
		Functions\expect( 'check_admin_referer' )->once()->with( 'hoolaha_share_approve_7' )->andThrow( new \RuntimeException( 'nonce' ) );
		$this->expectException( \RuntimeException::class );
		try {
			( new Share_Approval( $this->connected() ) )->handle();
		} finally {
			$this->assertSame( array(), $this->scheduled );
		}
	}

	/** @return array<string, array{string}> */
	public static function missing(): array {
		return array(
			'publish_posts' => array( 'publish_posts' ),
			'edit_post'     => array( 'edit_post' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'missing' )]
	public function test_a_missing_capability_dies_with_403( string $cap ): void {
		$_POST['post_id'] = '7';
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->alias( fn( $c ) => $cap !== $c );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'died' ) );
		$this->expectExceptionMessage( 'died' );
		( new Share_Approval( $this->connected() ) )->handle();
	}

	public function test_approval_queues_the_normal_job_once(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::AWAITING_APPROVAL );
		$this->assertTrue( ( new Share_Approval( $this->connected() ) )->approve( 7 ) );
		$this->assertSame( Share_Result::SCHEDULED, Share_Result::get( 7 )['status'] );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( array( 7 ), $this->scheduled[0][2] );
		$this->assertSame( 'Sharing "Hello & welcome" was approved and will be sent shortly.', $this->options[ Data::OPTION_ACTIVITY_LOG ][0]['message'] );
	}

	public function test_approval_honours_the_chosen_share_time(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::AWAITING_APPROVAL );
		$this->meta[7][ Data::META_SHARE_AT ] = time() + 3600;
		( new Share_Approval( $this->connected() ) )->approve( 7 );
		$this->assertSame( time() + 3600, $this->scheduled[0][0] );
	}

	public function test_nothing_is_queued_unless_the_post_waits_and_may_be_shared(): void {
		$this->stub_post( 7 );
		$approval = new Share_Approval( $this->connected() );
		$this->assertFalse( $approval->approve( 7 ), 'no result' );
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$this->assertFalse( $approval->approve( 7 ), 'already approved' );
		Share_Result::put( 7, Share_Result::AWAITING_APPROVAL );
		$this->assertFalse( ( new Share_Approval( $this->connected( false ) ) )->approve( 7 ), 'not connected' );
		$this->stub_post( 7, array( 'status' => 'draft' ) );
		$this->assertFalse( $approval->approve( 7 ), 'unpublished' );
		$this->assertSame( array(), $this->scheduled );
		$this->assertSame( Share_Result::AWAITING_APPROVAL, Share_Result::get( 7 )['status'] );
	}
}
