<?php
/**
 * Tests for the first-publication trigger.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Share;

use Brain\Monkey\Functions;
use Hoolaha\Data;
use Hoolaha\Share\Share_On_Publish;
use Hoolaha\Share\Share_Result;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/ShareTestCase.php';

final class ShareOnPublishTest extends ShareTestCase {

	private function subject( bool $share = true ): Share_On_Publish {
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		$status = $this->connected( $share );
		return new Share_On_Publish( $status );
	}

	private function post( int $id = 7 ): \WP_Post {
		$post     = new \WP_Post();
		$post->ID = $id; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		return $post;
	}

	public function test_first_publication_schedules_one_event_and_marks_it(): void {
		$this->stub_post( 7 );
		$this->subject()->on_transition( 'publish', 'draft', $this->post() );

		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( Data::CRON_SHARE, $this->scheduled[0][1] );
		$this->assertSame( array( 7 ), $this->scheduled[0][2] );
		$this->assertGreaterThan( time(), $this->scheduled[0][0], 'delayed so the meta box can save first' );
		$this->assertSame( Share_Result::SCHEDULED, Share_Result::get( 7 )['status'] ?? null );
	}

	public function test_scheduled_post_going_live_is_shared(): void {
		$this->stub_post( 7 );
		$this->subject()->on_transition( 'publish', 'future', $this->post() );
		$this->assertCount( 1, $this->scheduled );
	}

	/** @return array<string, array{string, string, array<string, mixed>}> */
	public static function skipped(): array {
		return array(
			'update of a published post' => array( 'publish', 'publish', array() ),
			'becoming a draft'           => array( 'draft', 'publish', array() ),
			'draft saved'                => array( 'draft', 'new', array( 'status' => 'draft' ) ),
			'private'                    => array( 'private', 'draft', array( 'status' => 'private' ) ),
			'password protected'         => array( 'publish', 'draft', array( 'password' => 'secret' ) ),
			'non public type'            => array( 'publish', 'draft', array( 'public' => false ) ),
			'type not shared by default' => array( 'publish', 'draft', array( 'type' => 'page' ) ),
		);
	}

	/** @param array<string, mixed> $post */
	#[DataProvider( 'skipped' )]
	public function test_never_schedules( string $to, string $from, array $post ): void {
		$this->stub_post( 7, $post );
		$this->subject()->on_transition( $to, $from, $this->post() );
		$this->assertSame( array(), $this->scheduled );
		$this->assertFalse( Share_Result::exists( 7 ) );
	}

	public function test_does_not_share_again_after_unpublish_and_republish(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::POSTED );
		$this->subject()->on_transition( 'publish', 'draft', $this->post() );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_nothing_is_queued_when_sharing_is_not_connected(): void {
		$this->stub_post( 7 );
		$this->subject( false )->on_transition( 'publish', 'draft', $this->post() );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_queues_without_default_channels_so_the_post_choice_can_apply(): void {
		$this->stub_post( 7 );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'platforms' => array() );
		$this->subject()->on_transition( 'publish', 'draft', $this->post() );
		$this->assertCount( 1, $this->scheduled );
	}

	public function test_revisions_are_ignored(): void {
		$this->stub_post( 7 );
		$subject = $this->subject();
		Functions\when( 'wp_is_post_revision' )->justReturn( 6 );
		$subject->on_transition( 'publish', 'draft', $this->post() );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_the_category_is_not_tested_at_publication_because_the_block_editor_saves_it_later(): void {
		$this->stub_post( 7 );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'categories' => array( 5 ) );
		$this->assertFalse( Share_On_Publish::is_shareable( 7 ) );
		$this->subject()->on_transition( 'publish', 'draft', $this->post() );
		$this->assertCount( 1, $this->scheduled );
	}

	public function test_with_approval_required_the_post_waits_and_no_job_is_queued(): void {
		$this->stub_post( 7 );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'require_approval' => true );
		$this->subject()->on_transition( 'publish', 'draft', $this->post() );
		$this->assertSame( array(), $this->scheduled );
		$this->assertSame( Share_Result::AWAITING_APPROVAL, Share_Result::get( 7 )['status'] ?? null );
		$entry = $this->options[ Data::OPTION_ACTIVITY_LOG ][0];
		$this->assertSame( array( 'warning', 'approval_waiting' ), array( $entry['level'], $entry['code'] ) );
		$this->assertStringContainsString( 'Open the post and press Approve and share.', $entry['message'] );
	}

	public function test_a_post_that_waits_is_not_queued_again_on_republish(): void {
		$this->stub_post( 7 );
		Share_Result::put( 7, Share_Result::AWAITING_APPROVAL );
		$this->subject()->on_transition( 'publish', 'draft', $this->post() );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_is_shareable_follows_the_site_settings(): void {
		$this->stub_post( 7 );
		$this->assertTrue( Share_On_Publish::is_shareable( 7 ) );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'post_types' => array( 'page' ) );
		$this->assertFalse( Share_On_Publish::is_shareable( 7 ) );
	}
}
