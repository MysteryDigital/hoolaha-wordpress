<?php
/**
 * Tests for Assets: the stylesheet loads on our screens only.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Admin\Assets;
use PHPUnit\Framework\TestCase;

/** Assets tests. */
final class AssetsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		if ( ! defined( 'HOOLAHA_FILE' ) ) {
			define( 'HOOLAHA_FILE', '/plugin/hoolaha.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}
		if ( ! defined( 'HOOLAHA_VERSION' ) ) {
			define( 'HOOLAHA_VERSION', '0.0.0' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_loads_the_stylesheet_on_each_hoolaha_screen(): void {
		Functions\when( 'plugins_url' )->justReturn( 'https://example.test/admin.css' );
		Functions\expect( 'wp_enqueue_style' )->times( 3 )->with( 'hoolaha-admin', 'https://example.test/admin.css', array(), \Mockery::type( 'string' ) );
		foreach ( array( 'settings_page_hoolaha', 'posts_page_hoolaha-articles', 'tools_page_hoolaha-activity' ) as $hook ) {
			( new Assets() )->enqueue( $hook );
		}
		$this->addToAssertionCount( 1 );
	}

	public function test_loads_nothing_elsewhere(): void {
		Functions\expect( 'wp_enqueue_style' )->never();
		( new Assets() )->enqueue( 'edit.php' );
		( new Assets() )->enqueue( 'settings_page_other' );
		$this->addToAssertionCount( 1 );
	}
}
