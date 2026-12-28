<?php
/**
 * Tests for the cron job that talks to Hoolaha.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Share;

use Hoolaha\Api\Api_Exception;
use Hoolaha\Data;
use Hoolaha\Share\Share_Job;
use Hoolaha\Share\Share_Result;
use Hoolaha\Share\Share_Settings;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/ShareTestCase.php';

final class ShareJobTest extends ShareTestCase {

	private const OK = array(
		'post_id'  => 'hp-1',
		'status'   => 'posted',
		'channels' => array(
			array(
				'platform'         => 'linkedin',
				'status'           => 'posted',
				'platform_post_id' => 'urn:1',
				'published_at'     => null,
				'error_code'       => null,
				'error_message'    => 'raw <b>Hoolaha text</b>',
				'retryable'        => false,
				'reason'           => null,
			),
		),
	);

	/**
	 * Set up one scheduled post.
	 *
	 * @param list<array<string, mixed>|\Throwable> $responses Publish answers.
	 * @param bool                                  $share     Whether the key may publish.
	 * @param array<mixed>|\Throwable|null          $channels  Connected channels, null for the default two.
	 * @return array{Share_Job, \Hoolaha\Api\Publish_Api}
	 */
	private function arrange( array $responses, bool $share = true, array|\Throwable|null $channels = null ): array {
		$this->stub_post( 7 );
		$this->options[ Data::OPTION_BRAND_ID ]       = self::BRAND;
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'platforms' => array( 'linkedin', 'bluesky' ) );
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$status = $this->connected( $share );
		$api    = $this->fake_api( $responses, $channels );
		return array( new Share_Job( $api, $status, new Share_Settings( $api, $status ) ), $api );
	}

	public function test_success_sends_only_title_excerpt_and_link_and_stores_clean_result(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		$job->run( 7 );

		$this->assertSame( array( array( '7:1', self::BRAND, "Hello & welcome\n\nA short summary.\n\nhttps://example.test/hello/", array( 'linkedin', 'bluesky' ) ) ), $api->calls );
		$result = Share_Result::get( 7 );
		$this->assertSame( 'posted', $result['status'] );
		$this->assertSame( 'hp-1', $result['post_id'] );
		$this->assertArrayNotHasKey( 'error_message', $result['channels'][0], 'Hoolaha text is never stored (E10)' );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_caption_replaces_title_and_excerpt(): void {
		[ $job, $api ]                            = $this->arrange( array( self::OK ) );
		$this->meta[7][ Share_Job::META_CAPTION ] = 'My own words';
		$job->run( 7 );
		$this->assertSame( "My own words\n\nhttps://example.test/hello/", $api->calls[0][2] );
	}

	public function test_unreachable_backs_off_1_5_30_minutes_then_fails(): void {
		$err      = Api_Exception::from_response( 503 );
		[ $job ]  = $this->arrange( array( $err, $err, $err, $err ) );
		$expected = array( 60, 300, 1800 );
		foreach ( $expected as $i => $delay ) {
			$before = time();
			$job->run( 7 );
			$this->assertSame( Share_Result::RETRYING, Share_Result::get( 7 )['status'] );
			$this->assertSame( $i + 1, Share_Result::get( 7 )['attempts'] );
			$this->assertEqualsWithDelta( $before + $delay, $this->scheduled[ $i ][0], 2 );
		}
		$job->run( 7 );
		$this->assertSame( Share_Result::FAILED, Share_Result::get( 7 )['status'] );
		$this->assertCount( 3, $this->scheduled, 'no fourth retry' );
	}

	public function test_retry_reuses_the_same_idempotency_key(): void {
		[ $job, $api ] = $this->arrange( array( Api_Exception::from_response( 500 ), self::OK ) );
		$job->run( 7 );
		$job->run( 7 );
		$this->assertSame( $api->calls[0][0], $api->calls[1][0] );
		$this->assertSame( 'posted', Share_Result::get( 7 )['status'] );
	}

	/** @return array<string, array{int, string}> */
	public static function permanent(): array {
		return array(
			'unauthorized'          => array( 401, '' ),
			'suspended'             => array( 403, '' ),
			'quota'                 => array( 429, 'publish_quota_exceeded' ),
			'channel not connected' => array( 422, 'channel_not_connected' ),
		);
	}

	#[DataProvider( 'permanent' )]
	public function test_permanent_errors_are_not_retried( int $status, string $code ): void {
		[ $job, $api ] = $this->arrange( array( Api_Exception::from_response( $status, $code ) ) );
		$job->run( 7 );
		$this->assertSame( Share_Result::FAILED, Share_Result::get( 7 )['status'] );
		$this->assertSame( array(), $this->scheduled );
		$this->assertCount( 1, $api->calls );
		$this->assertNotSame( '', Share_Result::get( 7 )['message'] );
	}

	public function test_conflict_bumps_revision_and_retries_once(): void {
		[ $job, $api ] = $this->arrange( array( Api_Exception::from_response( 409, 'idempotency_key_reuse' ), self::OK ) );
		$job->run( 7 );
		$this->assertSame( array( '7:1', '7:2' ), array_column( $api->calls, 0 ) );
		$this->assertSame( 'posted', Share_Result::get( 7 )['status'] );
	}

	public function test_second_conflict_fails(): void {
		$c             = Api_Exception::from_response( 409 );
		[ $job, $api ] = $this->arrange( array( $c, $c, self::OK ) );
		$job->run( 7 );
		$this->assertCount( 2, $api->calls );
		$this->assertSame( Share_Result::FAILED, Share_Result::get( 7 )['status'] );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function not_shareable(): array {
		return array(
			'draft'    => array( array( 'status' => 'draft' ) ),
			'private'  => array( array( 'status' => 'private' ) ),
			'password' => array( array( 'password' => 'x' ) ),
		);
	}

	/** @param array<string, mixed> $post */
	#[DataProvider( 'not_shareable' )]
	public function test_post_changed_before_the_job_ran_sends_nothing( array $post ): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		$this->stub_post( 7, $post );
		$job->run( 7 );
		$this->assertSame( array(), $api->calls );
		$this->assertFalse( Share_Result::exists( 7 ), 'placeholder removed so a later publication can share' );
	}

	public function test_sharing_switched_off_in_the_meta_box_sends_nothing(): void {
		[ $job, $api ]                             = $this->arrange( array( self::OK ) );
		$this->meta[7][ Data::META_SHARE_ENABLED ] = '0';
		$job->run( 7 );
		$this->assertSame( array(), $api->calls );
		$this->assertFalse( Share_Result::exists( 7 ) );
	}

	public function test_duplicate_event_after_success_does_nothing(): void {
		[ $job, $api ] = $this->arrange( array( self::OK, self::OK ) );
		$job->run( 7 );
		$job->run( 7 );
		$this->assertCount( 1, $api->calls );
	}

	public function test_disconnected_site_sends_nothing(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ), false );
		$job->run( 7 );
		$this->assertSame( array(), $api->calls );
		$this->assertSame( Share_Result::FAILED, Share_Result::get( 7 )['status'] );
	}

	public function test_retry_with_limited_channels_sends_only_those(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		Share_Result::put(
			7,
			Share_Result::SCHEDULED,
			array(
				array(
					'platform'         => 'bluesky',
					'status'           => 'failed',
					'platform_post_id' => null,
					'published_at'     => null,
					'error_code'       => null,
					'retryable'        => false,
					'reason'           => null,
				),
			),
			'',
			0,
			'hp-0'
		);
		$job->run( 7 );
		$this->assertSame( array( 'bluesky' ), $api->calls[0][3] );
	}

	public function test_unknown_status_from_hoolaha_is_stored_as_failed(): void {
		[ $job ] = $this->arrange(
			array(
				array(
					'post_id'  => 'x',
					'status'   => 'weird',
					'channels' => array( 'junk', array( 'platform' => 5 ) ),
				),
			)
		);
		$job->run( 7 );
		$this->assertSame( 'failed', Share_Result::get( 7 )['status'] );
		$this->assertSame( array(), Share_Result::get( 7 )['channels'] );
	}

	public function test_retry_merges_with_the_earlier_outcomes(): void {
		$ok                            = self::OK;
		$ok['channels'][0]['platform'] = 'bluesky';
		[ $job, $api ]                 = $this->arrange( array( $ok ) );
		$out                           = static fn( string $p, string $st ): array => array(
			'platform'         => $p,
			'status'           => $st,
			'platform_post_id' => null,
			'published_at'     => null,
			'error_code'       => null,
			'retryable'        => false,
			'reason'           => null,
		);
		Share_Result::put( 7, Share_Result::SCHEDULED, array( $out( 'linkedin', 'posted' ), $out( 'bluesky', 'failed' ) ), '', 0, 'hp-0' );
		$job->run( 7 );

		$this->assertSame( array( 'bluesky' ), $api->calls[0][3] );
		$result = Share_Result::get( 7 );
		$this->assertSame( array( 'linkedin', 'bluesky' ), array_column( $result['channels'], 'platform' ) );
		$this->assertSame( 'posted', $result['channels'][0]['status'] );
		$this->assertSame( 'posted', $result['status'] );
	}

	public function test_a_failed_retry_stays_partial_when_another_channel_posted(): void {
		$bad                            = self::OK;
		$bad['status']                  = 'failed';
		$bad['channels'][0]['platform'] = 'bluesky';
		$bad['channels'][0]['status']   = 'failed';
		[ $job ]                        = $this->arrange( array( $bad ) );
		$out                            = static fn( string $p, string $st ): array => array(
			'platform'         => $p,
			'status'           => $st,
			'platform_post_id' => null,
			'published_at'     => null,
			'error_code'       => null,
			'retryable'        => false,
			'reason'           => null,
		);
		Share_Result::put( 7, Share_Result::SCHEDULED, array( $out( 'linkedin', 'posted' ), $out( 'bluesky', 'failed' ) ) );
		$job->run( 7 );
		$this->assertSame( 'partial', Share_Result::get( 7 )['status'] );
	}

	private function linkedin_only(): array {
		return array(
			array(
				'brand_id'       => self::BRAND,
				'platform'       => 'linkedin',
				'display_handle' => 'a',
			),
		);
	}

	public function test_a_channel_that_is_no_longer_connected_is_skipped_and_the_rest_is_sent(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ), true, $this->linkedin_only() );
		$job->run( 7 );

		$this->assertSame( array( 'linkedin' ), $api->calls[0][3] );
		$result = Share_Result::get( 7 );
		$this->assertSame( 'posted', $result['status'] );
		$gone = array_values( array_filter( $result['channels'], static fn( array $c ): bool => 'bluesky' === $c['platform'] ) );
		$this->assertSame( 'skipped', $gone[0]['status'] );
		$this->assertSame( Share_Result::CHANNEL_GONE, $gone[0]['reason'] );
	}

	public function test_when_no_chosen_channel_is_connected_the_share_fails_and_nothing_is_sent(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ), true, array() );
		$job->run( 7 );

		$this->assertSame( array(), $api->calls );
		$result = Share_Result::get( 7 );
		$this->assertSame( Share_Result::FAILED, $result['status'] );
		$this->assertSame( 'Channel no longer connected.', $result['message'] );
		$this->assertSame( array( 'linkedin', 'bluesky' ), array_column( $result['channels'], 'platform' ) );
		$this->assertSame( array( 'skipped', 'skipped' ), array_column( $result['channels'], 'status' ) );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_the_channel_list_is_the_cached_one(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ), true, array() );
		$this->options[ 'transient_hoolaha_channels_' . md5( self::BRAND ) ] = $this->linkedin_only();
		$job->run( 7 );
		$this->assertSame( array( 'linkedin' ), $api->calls[0][3] );
	}

	public function test_a_channel_list_outage_does_not_block_the_send(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ), true, Api_Exception::from_response( 503 ) );
		$job->run( 7 );
		$this->assertCount( 1, $api->calls );
		$this->assertSame( array( 'linkedin', 'bluesky' ), $api->calls[0][3] );
	}

	public function test_a_channel_list_outage_costs_one_attempt_not_two(): void {
		[ $job, $api ] = $this->arrange( array( Api_Exception::from_response( 503 ) ), true, Api_Exception::from_response( 503 ) );
		$job->run( 7 );
		$this->assertCount( 1, $api->calls );
		$this->assertSame( 1, Share_Result::get( 7 )['attempts'] );
		$this->assertSame( Share_Result::RETRYING, Share_Result::get( 7 )['status'] );
	}

	/** @return array<string, array{string}> */
	public static function settled(): array {
		return array(
			'posted'            => array( Share_Result::POSTED ),
			'partial'           => array( Share_Result::PARTIAL ),
			'queued'            => array( Share_Result::QUEUED ),
			'failed'            => array( Share_Result::FAILED ),
			'awaiting approval' => array( Share_Result::AWAITING_APPROVAL ),
		);
	}

	#[DataProvider( 'settled' )]
	public function test_a_stray_event_for_a_result_that_is_not_waiting_sends_nothing( string $status ): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		Share_Result::put( 7, $status );
		$job->run( 7 );
		$this->assertSame( array(), $api->calls );
		$this->assertSame( $status, Share_Result::get( 7 )['status'] );
	}

	public function test_a_stray_event_for_a_post_never_queued_sends_nothing(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		$job->run( 8 );
		$this->assertSame( array(), $api->calls );
	}

	public function test_a_post_type_the_settings_do_not_share_sends_nothing(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		$this->stub_post( 7, array( 'type' => 'page' ) );
		$job->run( 7 );
		$this->assertSame( array(), $api->calls );
		$this->assertFalse( Share_Result::exists( 7 ) );
	}

	public function test_a_category_the_settings_do_not_share_sends_nothing(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		$this->options[ Data::OPTION_SHARE_SETTINGS ]['categories'] = array( 5 );
		$job->run( 7 );
		$this->assertSame( array(), $api->calls );
	}

	public function test_the_job_never_runs_before_the_chosen_time(): void {
		[ $job, $api ]                        = $this->arrange( array( self::OK ) );
		$this->meta[7][ Data::META_SHARE_AT ] = time() + 3600;
		$job->run( 7 );

		$this->assertSame( array(), $api->calls );
		$this->assertSame( Share_Result::SCHEDULED, Share_Result::get( 7 )['status'] );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( time() + 3600, $this->scheduled[0][0] );
		$this->assertSame( array( array( Data::CRON_SHARE, array( 7 ) ) ), $this->cleared, 'one event only' );
	}

	public function test_a_chosen_time_that_has_passed_sends(): void {
		[ $job, $api ]                        = $this->arrange( array( self::OK ) );
		$this->meta[7][ Data::META_SHARE_AT ] = time() - 5;
		$job->run( 7 );
		$this->assertCount( 1, $api->calls );
	}

	public function test_schedule_waits_for_the_later_of_the_delay_and_the_chosen_time(): void {
		Share_Job::schedule( 7, 60 );
		$this->assertEqualsWithDelta( time() + 60, $this->scheduled[0][0], 2 );
		$this->meta[7][ Data::META_SHARE_AT ] = time() + 7200;
		Share_Job::schedule( 7, 60 );
		$this->assertSame( time() + 7200, $this->scheduled[1][0] );
		$this->assertCount( 2, $this->cleared );
	}

	/** @return array<string, array{string}> */
	public static function blank_captions(): array {
		return array(
			'empty'      => array( '' ),
			'spaces'     => array( '   ' ),
			'whitespace' => array( " \n\t " ),
		);
	}

	#[DataProvider( 'blank_captions' )]
	public function test_a_blank_caption_falls_back_to_title_and_excerpt( string $caption ): void {
		$this->stub_post( 7 );
		$this->meta[7][ Share_Job::META_CAPTION ] = $caption;
		$this->assertSame( "Hello & welcome\n\nA short summary.\n\nhttps://example.test/hello/", Share_Job::text( 7 ) );
	}

	public function test_every_attempt_is_logged_without_the_post_text(): void {
		[ $job ] = $this->arrange( array( self::OK ) );
		$job->run( 7 );
		$log = $this->options[ Data::OPTION_ACTIVITY_LOG ];
		$this->assertCount( 1, $log );
		$this->assertSame( 'share', $log[0]['type'] );
		$this->assertSame( 'Shared "Hello & welcome" to LinkedIn.', $log[0]['message'] );
		$this->assertSame( array( 'ok', '' ), array( $log[0]['level'], $log[0]['code'] ) );
	}

	public function test_a_queued_retry_does_not_send_after_sharing_was_switched_off(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		Share_Result::put( 7, Share_Result::SCHEDULED, array( $this->outcome( 'bluesky', 'failed' ) ), '', 0, 'hp-0' );
		$this->meta[7][ Data::META_SHARE_ENABLED ] = '0';
		$job->run( 7 );
		$this->assertSame( array(), $api->calls );
		$result = Share_Result::get( 7 );
		$this->assertSame( Share_Result::FAILED, $result['status'] );
		$this->assertSame( 'This post can no longer be shared.', $result['message'] );
		$this->assertSame( 'failed', $result['channels'][0]['status'], 'the record of what happened stays' );
	}

	public function test_a_queued_retry_does_not_send_for_a_post_that_was_unpublished(): void {
		[ $job, $api ] = $this->arrange( array( self::OK ) );
		Share_Result::put( 7, Share_Result::RETRYING, array( $this->outcome( 'bluesky', 'failed' ) ), '', 1, 'hp-0' );
		$this->stub_post( 7, array( 'status' => 'draft' ) );
		$job->run( 7 );
		$this->assertSame( array(), $api->calls );
		$this->assertSame( Share_Result::FAILED, Share_Result::get( 7 )['status'] );
	}
	public function test_a_disconnected_channel_is_logged_as_a_plain_problem_sentence(): void {
		[ $job ] = $this->arrange( array( self::OK ), true, array() );
		$job->run( 7 );
		$entry = $this->options[ Data::OPTION_ACTIVITY_LOG ][0];
		$this->assertSame( 'Sharing "Hello & welcome" to LinkedIn, Bluesky failed: the channel was disconnected in Hoolaha. Reconnect it at hoolaha.net, then press Retry.', $entry['message'] );
		$this->assertSame( array( 'problem', 'channel_no_longer_connected' ), array( $entry['level'], $entry['code'] ) );
	}

	public function test_a_retryable_failure_is_a_warning_and_a_used_up_limit_has_its_own_code(): void {
		[ $job ] = $this->arrange( array( Api_Exception::from_response( 503 ) ) );
		$job->run( 7 );
		$entry = $this->options[ Data::OPTION_ACTIVITY_LOG ][0];
		$this->assertSame( array( 'warning', 'unreachable' ), array( $entry['level'], $entry['code'] ) );

		$this->options = array();
		[ $job ]       = $this->arrange( array( Api_Exception::from_response( 429, 'publish_quota_exceeded' ) ) );
		$job->run( 7 );
		$this->assertSame( 'share_cap_reached', $this->options[ Data::OPTION_ACTIVITY_LOG ][0]['code'] );
	}

	public function test_a_422_for_a_missing_channel_reads_as_a_disconnected_channel(): void {
		[ $job ] = $this->arrange( array( Api_Exception::from_response( 422, 'channel_not_connected' ) ) );
		$job->run( 7 );
		$this->assertSame( 'channel_no_longer_connected', $this->options[ Data::OPTION_ACTIVITY_LOG ][0]['code'] );
	}

	public function test_a_sharing_site_without_a_brand_logs_the_missing_brand(): void {
		[ $job ]                                = $this->arrange( array( self::OK ) );
		$this->options[ Data::OPTION_BRAND_ID ] = '';
		$job->run( 7 );
		$this->assertSame( 'brand_missing', $this->options[ Data::OPTION_ACTIVITY_LOG ][0]['code'] );
	}
}
