<?php
/**
 * Tests for the import settings sanitizer.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Import;

require_once __DIR__ . '/wp-stubs.php';

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Data;
use Hoolaha\Import\Import_Settings;
use PHPUnit\Framework\TestCase;

final class ImportSettingsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			array(
				'sanitize_text_field' => static fn( $v ) => trim( strip_tags( $v ) ),
				'absint'              => static fn( $v ) => abs( (int) $v ),
				'__'                  => static fn( $v ) => $v,
			)
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_defaults_never_publish_and_have_no_disclosure(): void {
		Functions\expect( 'get_option' )->with( Data::OPTION_IMPORT_SETTINGS, array() )->andReturn( array() );
		$s = ( new Import_Settings() )->get();
		$this->assertSame( 'draft', $s['status'] );
		$this->assertFalse( $s['disclosure_enabled'] );
	}

	public function test_get_ignores_unknown_stored_keys(): void {
		Functions\expect( 'get_option' )->andReturn(
			array(
				'status' => 'pending',
				'evil'   => 1,
			)
		);
		$s = ( new Import_Settings() )->get();
		$this->assertSame( 'pending', $s['status'] );
		$this->assertArrayNotHasKey( 'evil', $s );
	}

	public function test_garbage_input_gives_defaults(): void {
		$s = ( new Import_Settings() )->sanitize( 'nope' );
		$this->assertSame( 'draft', $s['status'] );
		$this->assertSame( 0, $s['author'] );
		$this->assertFalse( $s['disclosure_enabled'] );
		$this->assertSame( 'bottom', $s['disclosure_position'] );
	}

	public function test_unknown_status_falls_back_to_draft(): void {
		$this->assertSame( 'draft', ( new Import_Settings() )->sanitize( array( 'status' => 'future' ) )['status'] );
		$this->assertSame( 'draft', ( new Import_Settings() )->sanitize( array( 'status' => array( 'publish' ) ) )['status'] );
	}

	public function test_publish_needs_the_capability(): void {
		Functions\expect( 'current_user_can' )->with( 'publish_posts' )->andReturn( false );
		$this->assertSame( 'draft', ( new Import_Settings() )->sanitize( array( 'status' => 'publish' ) )['status'] );
	}

	public function test_publish_is_kept_for_a_publisher(): void {
		Functions\expect( 'current_user_can' )->with( 'publish_posts' )->andReturn( true );
		$this->assertSame( 'publish', ( new Import_Settings() )->sanitize( array( 'status' => 'publish' ) )['status'] );
	}

	public function test_unknown_author_and_category_reset(): void {
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'term_exists' )->justReturn( null );
		$s = ( new Import_Settings() )->sanitize(
			array(
				'author'   => '99',
				'category' => '-5',
			)
		);
		$this->assertSame( 0, $s['author'] );
		$this->assertSame( 0, $s['category'] );
	}

	public function test_valid_author_and_category_are_kept(): void {
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'ID' => 3 ) );
		Functions\when( 'term_exists' )->justReturn( array( 'term_id' => 7 ) );
		$s = ( new Import_Settings() )->sanitize(
			array(
				'author'   => '3',
				'category' => '7',
			)
		);
		$this->assertSame( 3, $s['author'] );
		$this->assertSame( 7, $s['category'] );
	}

	public function test_tags_are_normalised(): void {
		$s = ( new Import_Settings() )->sanitize( array( 'tags' => ' a , ,<b>b</b>,, c ' ) );
		$this->assertSame( 'a, b, c', $s['tags'] );
	}

	public function test_disclosure_options(): void {
		$s = ( new Import_Settings() )->sanitize(
			array(
				'disclosure_enabled'  => '1',
				'disclosure_text'     => '<b>AI</b> helped',
				'disclosure_position' => 'top',
			)
		);
		$this->assertTrue( $s['disclosure_enabled'] );
		$this->assertSame( 'AI helped', $s['disclosure_text'] );
		$this->assertSame( 'top', $s['disclosure_position'] );
	}

	public function test_empty_disclosure_text_uses_the_default_and_bad_position_is_bottom(): void {
		$s = ( new Import_Settings() )->sanitize(
			array(
				'disclosure_text'     => '  ',
				'disclosure_position' => 'middle',
			)
		);
		$this->assertNotSame( '', $s['disclosure_text'] );
		$this->assertSame( 'bottom', $s['disclosure_position'] );
	}

	public function test_auto_import_is_off_by_default_and_follows_the_checkbox(): void {
		$this->assertFalse( Import_Settings::defaults()['auto_import'] );
		$this->assertFalse( ( new Import_Settings() )->sanitize( array() )['auto_import'] );
		$this->assertTrue( ( new Import_Settings() )->sanitize( array( 'auto_import' => '1' ) )['auto_import'] );
	}
}
