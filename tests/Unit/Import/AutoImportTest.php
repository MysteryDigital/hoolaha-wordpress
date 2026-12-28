<?php
/**
 * Tests for automatic import (B8).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Import;

require_once __DIR__ . '/wp-stubs.php';

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Data;
use Hoolaha\Import\Auto_Import;
use Hoolaha\Import\Import_Settings;
use Hoolaha\Import\Importer;
use PHPUnit\Framework\TestCase;

final class AutoImportTest extends TestCase {

	private const BRAND = '11111111-1111-4111-8111-111111111111';

	/** @var list<array{0: string, 1: bool, 2: bool}> */
	private array $imports = array();
	/** @var list<string> */
	private array $logged = array();
	/** @var list<string> */
	private array $scheduled = array();
	/** @var list<string> */
	private array $cleared = array();

	/** @var bool The key may not read articles. */
	private bool $denied = false;

	/** @var bool Every import fails locally. */
	private bool $fail = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->imports   = array();
		$this->logged    = array();
		$this->scheduled = array();
		$this->cleared   = array();
		Functions\stubs(
			array(
				'__'                  => static fn( $v ) => $v,
				'sanitize_text_field' => static fn( $v ) => $v,
				'is_wp_error'         => static fn( $v ) => $v instanceof \WP_Error,
			)
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->logged = array_column( $value, 'message' );
				return true;
			}
		);
		Functions\when( 'wp_schedule_event' )->alias(
			function ( $when, $recurrence, $hook ) {
				$this->scheduled[] = $recurrence . ':' . $hook;
				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook ) {
				$this->cleared[] = $hook;
				return 1;
			}
		);
		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress core constant.
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $settings   Stored import settings.
	 * @param string               $state      Connection state.
	 * @param string               $brand      Stored brand ID.
	 * @param list<string>         $slugs      Upstream slugs, newest first.
	 * @param array<string, list<int>> $known  Posts by slug, trashed included.
	 * @param Api_Exception|null   $throw      List error.
	 */
	private function auto( array $settings, string $state = Connection_Status::CONNECTED, string $brand = self::BRAND, array $slugs = array(), array $known = array(), ?Api_Exception $throw = null ): Auto_Import {
		Functions\when( 'get_option' )->alias(
			static fn( $name, $default = false ) => match ( $name ) {
				Data::OPTION_BRAND_ID => $brand,
				Data::OPTION_IMPORT_SETTINGS => $settings,
				default => $default,
			}
		);
		$list = array_map(
			static fn( string $slug ) => array(
				'slug'            => $slug,
				'title'           => $slug,
				'excerpt'         => '',
				'cover_image_url' => null,
				'published_at'    => null,
			),
			$slugs
		);
		$api  = $this->createStub( Articles_Api::class );
		if ( $throw ) {
			$api->method( 'list_articles' )->willThrowException( $throw );
		} else {
			$api->method( 'list_articles' )->willReturn( $list );
		}
		$status = $this->createStub( Connection_Status::class );
		$status->method( 'articles_enabled' )->willReturn( ! $this->denied && Connection_Status::NONE !== $state );
		$importer = $this->createStub( Importer::class );
		$importer->method( 'posts_by_slug' )->willReturn( $known );
		$importer->method( 'import' )->willReturnCallback(
			function ( string $brand_id, string $slug, bool $copy, bool $draft ) {
				$this->imports[] = array( $slug, $copy, $draft );
				if ( $this->fail ) {
					return new \WP_Error( 'hoolaha_busy' );
				}
				return 100 + count( $this->imports );
			}
		);
		return new Auto_Import( $api, $status, new Import_Settings(), $importer );
	}

	public function test_imports_new_articles_as_drafts_and_never_as_copies(): void {
		$this->auto( array( 'auto_import' => true ), Connection_Status::CONNECTED, self::BRAND, array( 'a', 'b' ) )->run();
		$this->assertSame(
			array(
				array( 'a', false, true ),
				array( 'b', false, true ),
			),
			$this->imports
		);
	}

	public function test_at_most_five_a_run(): void {
		$this->auto( array( 'auto_import' => true ), Connection_Status::CONNECTED, self::BRAND, array( 'a', 'b', 'c', 'd', 'e', 'f', 'g' ) )->run();
		$this->assertCount( 5, $this->imports );
	}

	public function test_known_articles_including_trashed_ones_are_skipped(): void {
		$this->auto( array( 'auto_import' => true ), Connection_Status::CONNECTED, self::BRAND, array( 'a', 'b', 'c' ), array( 'a' => array( 1 ) ) )->run();
		$this->assertSame( array( 'b', 'c' ), array_column( $this->imports, 0 ) );
	}

	public function test_does_nothing_when_off_disconnected_or_without_a_brand(): void {
		$this->auto( array( 'auto_import' => false ), Connection_Status::CONNECTED, self::BRAND, array( 'a' ) )->run();
		$this->auto( array( 'auto_import' => true ), Connection_Status::NONE, self::BRAND, array( 'a' ) )->run();
		$this->auto( array( 'auto_import' => true ), Connection_Status::CONNECTED, '', array( 'a' ) )->run();
		$this->assertSame( array(), $this->imports );
	}

	public function test_a_key_that_cannot_read_articles_is_not_scheduled_and_does_not_run(): void {
		$this->denied = true;
		Functions\when( 'wp_next_scheduled' )->justReturn( 123 );
		$auto = $this->auto( array( 'auto_import' => true ), Connection_Status::CONNECTED, self::BRAND, array( 'a' ) );
		$auto->sync();
		$auto->run();
		$this->assertCount( 1, $this->cleared );
		$this->assertSame( array(), $this->imports );
	}

	public function test_failed_imports_count_towards_the_cap(): void {
		$this->fail = true;
		$this->auto( array( 'auto_import' => true ), Connection_Status::CONNECTED, self::BRAND, array( 'a', 'b', 'c', 'd', 'e', 'f', 'g' ) )->run();
		$this->assertCount( 5, $this->imports );
	}

	public function test_a_hoolaha_error_stops_the_run_and_is_logged_without_detail(): void {
		$this->auto( array( 'auto_import' => true ), Connection_Status::CONNECTED, self::BRAND, array( 'a' ), array(), Api_Exception::from_response( 429 ) )->run();
		$this->assertSame( array(), $this->imports );
		$this->assertSame( array( 'Automatic import stopped: Hoolaha asked this site to slow down. Wait a few minutes and try again. Nothing else is needed.' ), $this->logged );
	}

	public function test_schedules_hourly_when_wanted_and_unschedules_otherwise(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		$this->auto( array( 'auto_import' => true ) )->sync();
		$this->assertSame( array( 'hourly:hoolaha_auto_import' ), $this->scheduled );
		$this->assertSame( array(), $this->cleared );

		$this->scheduled = array();
		Functions\when( 'wp_next_scheduled' )->justReturn( 123 );
		$this->auto( array( 'auto_import' => true ) )->sync();
		$this->assertSame( array(), $this->scheduled, 'Already scheduled: no second event.' );
		$this->auto( array( 'auto_import' => false ) )->sync();
		$this->auto( array( 'auto_import' => true ), Connection_Status::NONE )->sync();
		$this->auto( array( 'auto_import' => true ), Connection_Status::CONNECTED, '' )->sync();
		$this->assertCount( 3, $this->cleared );
	}

	public function test_only_the_options_that_decide_the_schedule_trigger_a_sync(): void {
		Functions\expect( 'wp_next_scheduled' )->times( 4 )->andReturn( 123 );
		$auto = $this->auto( array( 'auto_import' => true ) );
		foreach ( array( Data::OPTION_IMPORT_SETTINGS, Data::OPTION_BRAND_ID, Data::OPTION_API_KEY, Data::OPTION_CONNECTION, 'cron', 'blogname' ) as $option ) {
			$auto->maybe_sync( $option );
		}
		$this->assertTrue( true );
	}
}
