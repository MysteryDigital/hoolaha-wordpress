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

	public function test_sanitize_keeps_public_post_types_and_falls_back_to_posts(): void {
		$s = $this->subject();
		$this->assertSame( array( 'post', 'page' ), $s->sanitize( array( 'post_types' => array( 'page', 'post', 'attachment', 'bogus', 5 ) ) )['post_types'] );
		foreach ( array( null, array(), array( 'post_types' => array() ), array( 'post_types' => 'page' ), array( 'post_types' => array( 'attachment' ) ) ) as $value ) {
			$this->assertSame( array( 'post' ), $s->sanitize( $value )['post_types'] );
		}
	}

	public function test_sanitize_keeps_category_ids_and_the_approval_switch(): void {
		$s = $this->subject();
		$this->assertSame( array( 3, 9 ), $s->sanitize( array( 'categories' => array( '3', 'x', 0, 9, '3', array( 4 ) ) ) )['categories'] );
		$this->assertSame( array(), $s->sanitize( array( 'categories' => 'all' ) )['categories'] );
		$this->assertTrue( $s->sanitize( array( 'require_approval' => '1' ) )['require_approval'] );
		$this->assertFalse( $s->sanitize( array() )['require_approval'] );
	}

	public function test_defaults_are_posts_every_category_and_no_approval(): void {
		$this->assertSame( array( 'post' ), Share_Settings::post_types() );
		$this->assertSame( array(), Share_Settings::categories() );
		$this->assertFalse( Share_Settings::requires_approval() );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array(
			'post_types'       => array( 'page' ),
			'categories'       => array( '4', 0 ),
			'require_approval' => true,
		);
		$this->assertSame( array( 'page' ), Share_Settings::post_types() );
		$this->assertSame( array( 4 ), Share_Settings::categories() );
		$this->assertTrue( Share_Settings::requires_approval() );
	}

	public function test_allows_only_the_chosen_post_types(): void {
		$this->stub_post( 7, array( 'type' => 'page' ) );
		$this->assertFalse( Share_Settings::allows( 7 ), 'pages are not shared by default' );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'post_types' => array( 'post', 'page' ) );
		$this->assertTrue( Share_Settings::allows( 7 ) );
		$this->stub_post( 7 );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'post_types' => array( 'page' ) );
		$this->assertFalse( Share_Settings::allows( 7 ) );
	}

	public function test_allows_only_the_chosen_categories_and_all_when_none_is_chosen(): void {
		$this->stub_post( 7, array( 'cats' => array( 1, 2 ) ) );
		$this->assertTrue( Share_Settings::allows( 7 ), 'empty means all' );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'categories' => array( 2 ) );
		$this->assertTrue( Share_Settings::allows( 7 ) );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'categories' => array( 8, 9 ) );
		$this->assertFalse( Share_Settings::allows( 7 ) );
		$this->stub_post( 7, array( 'cats' => array() ) );
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array( 'categories' => array( 2 ) );
		$this->assertFalse( Share_Settings::allows( 7 ), 'a post with no category is outside a category choice' );
	}

	public function test_a_type_without_categories_is_not_held_back_by_a_category_choice(): void {
		$this->stub_post(
			7,
			array(
				'type' => 'page',
				'cats' => array(),
			)
		);
		$this->options[ Data::OPTION_SHARE_SETTINGS ] = array(
			'post_types' => array( 'page' ),
			'categories' => array( 2 ),
		);
		$this->assertTrue( Share_Settings::allows( 7 ) );
	}

	public function test_share_time_reads_the_meta_and_never_goes_negative(): void {
		$this->assertSame( 0, Share_Settings::share_at( 7 ) );
		$this->meta[7][ Data::META_SHARE_AT ] = '1900';
		$this->assertSame( 1900, Share_Settings::share_at( 7 ) );
		$this->meta[7][ Data::META_SHARE_AT ] = -5;
		$this->assertSame( 0, Share_Settings::share_at( 7 ) );
	}
}
