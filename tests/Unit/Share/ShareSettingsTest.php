<?php
/**
 * Tests for the share defaults and channel filtering.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Share;

use Hoolaha\Data;
use Hoolaha\Share\Share_Settings;

require_once __DIR__ . '/ShareTestCase.php';

final class ShareSettingsTest extends ShareTestCase {

	private function subject( bool $share = true, array $channels = array() ): Share_Settings {
		return new Share_Settings( $this->fake_api( array(), $channels ), $this->connected( $share ) );
	}

	public function test_sanitize_keeps_only_known_platforms(): void {
		$out = $this->subject()->sanitize( array( 'platforms' => array( 'linkedin', 'x', 'myspace', array( 'x' ), 5, 'linkedin', '<script>' ) ) );
		$this->assertSame( array( 'linkedin', 'x' ), $out['platforms'] );
	}

	public function test_sanitize_survives_hostile_shapes(): void {
		foreach ( array( null, 'linkedin', 5, array(), array( 'platforms' => 'linkedin' ) ) as $value ) {
			$this->assertSame( array(), $this->subject()->sanitize( $value )['platforms'] );
		}
	}

	public function test_post_choice_wins_over_defaults_and_off_switch_wins_over_all(): void {
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'platforms' => array( 'linkedin' ) );
		$s = $this->subject();
		$this->assertSame( array( 'linkedin' ), $s->platforms_for_post( 1 ) );

		$this->meta[1][ Data::META_SHARE_PLATFORMS ] = array( 'bluesky', 'bogus' );
		$this->assertSame( array( 'bluesky' ), $s->platforms_for_post( 1 ) );

		$this->meta[1][ Data::META_SHARE_ENABLED ] = '0';
		$this->assertSame( array(), $s->platforms_for_post( 1 ) );
	}

	public function test_channels_are_limited_to_the_configured_brand_and_known_platforms(): void {
		$this->options[ Data::OPTION_BRAND_ID ] = self::BRAND;
		$other                                  = '22222222-2222-4222-8222-222222222222';
		$list                                   = array(
			array(
				'brand_id'       => self::BRAND,
				'platform'       => 'linkedin',
				'display_handle' => 'a',
			),
			array(
				'brand_id'       => $other,
				'platform'       => 'x',
				'display_handle' => 'b',
			),
			array(
				'brand_id'       => self::BRAND,
				'platform'       => 'myspace',
				'display_handle' => 'c',
			),
		);
		$this->assertSame( array( $list[0] ), $this->subject( true, $list )->channels() );
	}

	public function test_no_channels_without_brand_or_connection(): void {
		$list = array(
			array(
				'brand_id'       => self::BRAND,
				'platform'       => 'x',
				'display_handle' => 'b',
			),
		);
		$this->assertSame( array(), $this->subject( true, $list )->channels() );
		$this->options[ Data::OPTION_BRAND_ID ] = self::BRAND;
		$this->assertSame( array(), $this->subject( false, $list )->channels() );
	}

	public function test_channel_list_is_cached_between_calls(): void {
		$this->options[ Data::OPTION_BRAND_ID ] = self::BRAND;
		$list                                   = array(
			array(
				'brand_id'       => self::BRAND,
				'platform'       => 'x',
				'display_handle' => 'b',
			),
		);
		$this->subject( true, $list )->channels();
		$this->assertSame( array( $list[0] ), $this->subject( true, array() )->channels(), 'the second call reads the cache, not the empty API' );
	}
}
