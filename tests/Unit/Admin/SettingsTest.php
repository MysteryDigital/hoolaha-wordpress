<?php
/**
 * Tests for the settings sanitizer.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Admin\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs( array( 'sanitize_text_field' => static fn( $v ) => $v ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_new_key_is_trimmed_and_stored(): void {
		$this->assertSame( 'abc123', ( new Settings() )->sanitize_key_value( '  abc123  ' ) );
	}

	#[DataProvider( 'empty_values' )]
	public function test_empty_submission_keeps_the_stored_key( mixed $submitted ): void {
		Functions\expect( 'get_option' )->once()->with( Settings::OPTION_KEY, '' )->andReturn( 'saved-key' );

		$this->assertSame( 'saved-key', ( new Settings() )->sanitize_key_value( $submitted ) );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function empty_values(): array {
		return array(
			'empty string' => array( '' ),
			'whitespace'   => array( '   ' ),
			'null'         => array( null ),
			'array'        => array( array( 'x' ) ),
		);
	}
}
