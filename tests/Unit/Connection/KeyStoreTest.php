<?php
/**
 * Tests for Key_Store.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Connection;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Connection\Credentials;
use Hoolaha\Connection\Key_Store;
use Hoolaha\Data;
use PHPUnit\Framework\TestCase;

final class KeyStoreTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function store( bool $locked ): Key_Store {
		$credentials = $this->createStub( Credentials::class );
		$credentials->method( 'is_locked' )->willReturn( $locked );
		return new Key_Store( $credentials );
	}

	public function test_clear_deletes_the_key_past_the_sanitize_filter_and_drops_the_cache(): void {
		Functions\expect( 'delete_option' )->once()->with( Data::OPTION_API_KEY );
		Functions\expect( 'delete_option' )->once()->with( Data::OPTION_CONNECTION );
		// Not autoloaded, so a later save does not re-create it with autoload on.
		Functions\expect( 'add_option' )->once()->with( Data::OPTION_API_KEY, '', '', false );
		$this->assertTrue( $this->store( false )->clear() );
	}

	public function test_clear_refuses_when_the_constant_holds_the_key(): void {
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'delete_option' )->never();
		$this->assertFalse( $this->store( true )->clear() );
	}
}
