<?php
/**
 * Tests for the plugin autoloader.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AutoloadTest extends TestCase {

	public function test_class_interface_and_root_names_resolve(): void {
		$this->assertTrue( class_exists( \Hoolaha\Api\Api_Exception::class ) );
		$this->assertTrue( interface_exists( \Hoolaha\Api\Transport::class ) );
		$this->assertTrue( class_exists( \Hoolaha\Plugin::class ) );
	}

	public function test_data_lists_cover_every_constant(): void {
		$all = array_values( ( new \ReflectionClass( \Hoolaha\Data::class ) )->getConstants() );
		$all = array_diff( $all, array( \Hoolaha\Data::CRON_SHARE, \Hoolaha\Data::CRON_AUTO_IMPORT ) );
		$this->assertEqualsCanonicalizing(
			$all,
			array_merge( \Hoolaha\Data::options(), \Hoolaha\Data::post_meta() )
		);
	}
}
