<?php
/**
 * Tests for Publish_Client.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Api;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Publish_Client;
use Hoolaha\Api\Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublishClientTest extends TestCase {

	private const BRAND = '123e4567-e89b-12d3-a456-426614174000';

	/** @var list<array{string, string, array<string, mixed>|null, array<string, string>}> */
	private array $calls = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_is_uuid' )->alias( static fn( $v ) => 1 === preg_match( '/^[0-9a-f-]{36}$/', (string) $v ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $answer Canned answer.
	 */
	private function client( array $answer ): Publish_Client {
		$this->calls = array();
		$calls       = &$this->calls;
		$transport   = new class( $answer, $calls ) implements Transport {
			/**
			 * @param array<string, mixed> $answer Answer.
			 * @param array<mixed>         $calls  Calls.
			 */
			public function __construct( private array $answer, private array &$calls ) {}

			public function request( string $method, string $path, ?array $json = null, array $headers = array() ): array {
				$this->calls[] = array( $method, $path, $json, $headers );
				return $this->answer;
			}
		};
		return new Publish_Client( $transport );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function post_body(): array {
		return array(
			'postId'   => 'p1',
			'status'   => 'partial',
			'channels' => array(
				array(
					'platform'       => 'linkedin',
					'status'         => 'posted',
					'platformPostId' => 'urn:1',
					'publishedAt'    => 't',
				),
				array(
					'platform'     => 'x',
					'status'       => 'skipped',
					'reason'       => 'plan_restricted',
					'retryable'    => true,
					'errorMessage' => 'raw',
				),
			),
		);
	}

	public function test_list_channels(): void {
		$list = $this->client(
			array(
				'channels' => array(
					array(
						'brandId'       => self::BRAND,
						'platform'      => 'bluesky',
						'displayHandle' => '@a',
					),
					array(
						'brandId'  => self::BRAND,
						'platform' => 'x',
					),
				),
			)
		)->list_channels();
		$this->assertSame( '@a', $list[0]['display_handle'] );
		$this->assertSame( '', $list[1]['display_handle'] );
		$this->assertSame( '/api/publish/v1/channels', $this->calls[0][1] );
	}

	public function test_list_channels_rejects_bad_shape(): void {
		$this->expectException( Api_Exception::class );
		$this->client( array( 'channels' => array( array( 'platform' => 'x' ) ) ) )->list_channels();
	}

	public function test_submit_sends_body_and_idempotency_header_and_maps_result(): void {
		$result = $this->client( $this->post_body() )->submit_post( '12:1', self::BRAND, 'Hi', array( 'linkedin', 'x' ), 'en' );

		$this->assertSame( 'POST', $this->calls[0][0] );
		$this->assertSame(
			array(
				'brandId'   => self::BRAND,
				'text'      => 'Hi',
				'platforms' => array( 'linkedin', 'x' ),
				'language'  => 'en',
			),
			$this->calls[0][2]
		);
		$this->assertSame( array( 'Idempotency-Key' => '12:1' ), $this->calls[0][3] );
		$this->assertSame( 'p1', $result['post_id'] );
		$this->assertSame( 'urn:1', $result['channels'][0]['platform_post_id'] );
		$this->assertTrue( $result['channels'][1]['retryable'] );
		$this->assertFalse( $result['channels'][0]['retryable'] );
		$this->assertSame( 'plan_restricted', $result['channels'][1]['reason'] );
	}

	public function test_language_is_omitted_when_null(): void {
		$this->client( $this->post_body() )->submit_post( 'k', self::BRAND, 'Hi', array( 'x' ) );
		$this->assertArrayNotHasKey( 'language', $this->calls[0][2] );
	}

	/**
	 * @return array<string, array{string, string, string, list<string>}>
	 */
	public static function bad_submits(): array {
		return array(
			'bad brand'        => array( 'k', 'nope', 'Hi', array( 'x' ) ),
			'empty key'        => array( '', self::BRAND, 'Hi', array( 'x' ) ),
			'newline in key'   => array( "k\r\nX-Evil: 1", self::BRAND, 'Hi', array( 'x' ) ),
			'trailing newline' => array( "k\n", self::BRAND, 'Hi', array( 'x' ) ),
			'key too long'     => array( str_repeat( 'a', 129 ), self::BRAND, 'Hi', array( 'x' ) ),
			'blank text'       => array( 'k', self::BRAND, '  ', array( 'x' ) ),
			'no platforms'     => array( 'k', self::BRAND, 'Hi', array() ),
			'11 platforms'     => array( 'k', self::BRAND, 'Hi', array_fill( 0, 11, 'x' ) ),
		);
	}

	/**
	 * @param list<string> $platforms Platforms.
	 */
	#[DataProvider( 'bad_submits' )]
	public function test_submit_refuses_bad_input_without_a_request( string $key, string $brand, string $text, array $platforms ): void {
		try {
			$this->client( $this->post_body() )->submit_post( $key, $brand, $text, $platforms );
			$this->fail( 'Expected exception.' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( array(), $this->calls );
		}
	}

	public function test_bad_post_status_is_invalid_response(): void {
		$body           = $this->post_body();
		$body['status'] = 'weird';
		$this->expectException( Api_Exception::class );
		$this->client( $body )->get_post( 'p1' );
	}

	public function test_get_post_encodes_id(): void {
		$this->client( $this->post_body() )->get_post( 'a/b' );
		$this->assertSame( '/api/publish/v1/posts/a%2Fb', $this->calls[0][1] );
	}
}
