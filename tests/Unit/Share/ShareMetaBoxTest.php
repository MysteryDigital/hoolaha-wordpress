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
}
