<?php
/**
 * Tests for Connection_Status.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Connection;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Api\Publish_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Connection\Credentials;
use Hoolaha\Data;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionStatusTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function make_status( bool $has_key, ?string $articles, ?string $share ): Connection_Status {
		$credentials = $this->createStub( Credentials::class );
		$credentials->method( 'has_key' )->willReturn( $has_key );
		$a = $this->createStub( Articles_Api::class );
		$p = $this->createStub( Publish_Api::class );
		if ( null === $articles ) {
			$a->method( 'get_quota' )->willReturn(
				array(
					'used'         => 0,
					'cap'          => 4,
					'period_start' => '',
					'period_end'   => '',
				)
			);
		} else {
			$a->method( 'get_quota' )->willThrowException( new Api_Exception( $articles ) );
		}
		if ( null === $share ) {
			$p->method( 'list_channels' )->willReturn( array() );
		} else {
			$p->method( 'list_channels' )->willThrowException( new Api_Exception( $share ) );
		}
		return new Connection_Status( $credentials, $a, $p );
	}

	/**
	 * @return array<string, array{?string, ?string, string, string, string}>
	 */
	public static function matrix(): array {
		$u = Api_Exception::UNAUTHORIZED;
		$n = Api_Exception::UNREACHABLE;
		return array(
			'both ok'                    => array( null, null, 'connected', 'ok', 'ok' ),
			'no publish scope'           => array( null, $u, 'connected', 'ok', 'denied' ),
			'no articles scope'          => array( $u, null, 'connected', 'denied', 'ok' ),
			'401 on both is invalid'     => array( $u, $u, 'unauthorized', 'denied', 'denied' ),
			'suspended on both'          => array( Api_Exception::FORBIDDEN_SCOPE, $u, 'unauthorized', 'denied', 'denied' ),
			'down'                       => array( $n, $n, 'unreachable', 'unknown', 'unknown' ),
			'401 and down is not proof'  => array( $u, $n, 'unreachable', 'denied', 'unknown' ),
			'one ok one down'            => array( null, $n, 'connected', 'ok', 'unknown' ),
			'publish route not deployed' => array( null, Api_Exception::NOT_FOUND, 'connected', 'ok', 'unknown' ),
		);
	}

	#[DataProvider( 'matrix' )]
	public function test_check_stores_the_result( ?string $articles, ?string $share, string $state, string $a_field, string $s_field ): void {
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			function ( string $name, array $value, bool $autoload ) use ( $state, $a_field, $s_field ) {
				$this->assertSame( Data::OPTION_CONNECTION, $name );
				$this->assertFalse( $autoload );
				$this->assertSame( $state, $value['state'] );
				$this->assertSame( $a_field, $value['articles'] );
				$this->assertSame( $s_field, $value['share'] );
				$this->assertIsInt( $value['checked_at'] );
				return true;
			}
		);
		$this->assertSame( $state, $this->make_status( true, $articles, $share )->check() );
	}

	public function test_check_without_key_makes_no_calls_and_clears_the_cache(): void {
		Functions\expect( 'delete_option' )->once()->with( Data::OPTION_CONNECTION );
		Functions\expect( 'update_option' )->never();
		$credentials = $this->createStub( Credentials::class );
		$credentials->method( 'has_key' )->willReturn( false );
		$a = $this->createMock( Articles_Api::class );
		$a->expects( $this->never() )->method( 'get_quota' );
		$p = $this->createMock( Publish_Api::class );
		$p->expects( $this->never() )->method( 'list_channels' );

		$this->assertSame( 'none', ( new Connection_Status( $credentials, $a, $p ) )->check() );
	}

	public function test_readers_use_the_cache_and_ignore_a_stale_one_after_disconnect(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'state'      => 'connected',
				'articles'   => 'ok',
				'share'      => 'denied',
				'checked_at' => 99,
			)
		);
		$status = $this->make_status( true, null, null );
		$this->assertTrue( $status->articles_enabled() );
		$this->assertFalse( $status->share_enabled() );
		$this->assertSame( 'denied', $status->feature( 'share' ) );
		$this->assertSame( 99, $status->checked_at() );

		$gone = $this->make_status( false, null, null );
		$this->assertFalse( $gone->articles_enabled() );
		$this->assertSame( 'unknown', $gone->feature( 'articles' ) );
	}

	public function test_garbage_cache_is_harmless(): void {
		Functions\when( 'get_option' )->justReturn( 'junk' );
		$status = $this->make_status( true, null, null );
		$this->assertSame( 'none', $status->state() );
		$this->assertSame( 0, $status->checked_at() );
	}

	public function test_a_failed_probe_does_not_switch_sharing_off(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'state'      => 'unreachable',
				'articles'   => 'unknown',
				'share'      => 'unknown',
				'checked_at' => 1,
			)
		);
		$this->assertTrue( $this->make_status( true, null, null )->share_enabled() );
	}
}
