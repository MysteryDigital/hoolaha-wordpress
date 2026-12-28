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

	private function arrange( array $responses, bool $share = true ): array {
		$this->stub_post( 7 );
		$this->options[ Data::OPTION_BRAND_ID ]       = self::BRAND;
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'platforms' => array( 'linkedin', 'bluesky' ) );
		Share_Result::put( 7, Share_Result::SCHEDULED );
		$status = $this->connected( $share );
		$api    = $this->fake_api( $responses );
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
}
