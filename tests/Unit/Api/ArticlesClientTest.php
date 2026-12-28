<?php
/**
 * Tests for Articles_Client.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Api;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Client;
use Hoolaha\Api\Transport;
use PHPUnit\Framework\TestCase;

final class ArticlesClientTest extends TestCase {

	private const BRAND = '123e4567-e89b-12d3-a456-426614174000';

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
	 * @param list<string>         $paths  Receives requested paths.
	 */
	private function client( array $answer, array &$paths = array() ): Articles_Client {
		$transport = new class( $answer, $paths ) implements Transport {
			/**
			 * @param array<string, mixed> $answer Answer.
			 * @param list<string>         $paths  Paths.
			 */
			public function __construct( private array $answer, private array &$paths ) {}

			public function request( string $method, string $path, ?array $json = null, array $headers = array() ): array {
				$this->paths[] = $method . ' ' . $path;
				return $this->answer;
			}
		};
		return new Articles_Client( $transport );
	}

	public function test_list_maps_fields(): void {
		$paths = array();
		$list  = $this->client(
			array(
				'articles' => array(
					array(
						'slug'          => 'a-b',
						'title'         => 'T',
						'excerpt'       => 'E',
						'coverImageUrl' => null,
						'publishedAt'   => '2026-01-01T00:00:00Z',
					),
				),
			),
			$paths
		)->list_articles( self::BRAND );

		$this->assertSame(
			array(
				array(
					'slug'            => 'a-b',
					'title'           => 'T',
					'excerpt'         => 'E',
					'cover_image_url' => null,
					'published_at'    => '2026-01-01T00:00:00Z',
				),
			),
			$list
		);
		$this->assertSame( array( 'GET /public/articlefactory/brands/' . self::BRAND . '/index.json' ), $paths );
	}

	public function test_empty_list_is_valid(): void {
		$this->assertSame( array(), $this->client( array( 'articles' => array() ) )->list_articles( self::BRAND ) );
	}

	public function test_list_rejects_bad_shapes(): void {
		foreach ( array(
			array(),
			array( 'articles' => 'x' ),
			array(
				'articles' => array(
					array(
						'slug'  => '',
						'title' => 'T',
					),
				),
			),
			array( 'articles' => array( 'x' ) ),
			array(
				'articles' => array(
					array(
						'slug'  => 's',
						'title' => 5,
					),
				),
			),
		) as $answer ) {
			try {
				$this->client( $answer )->list_articles( self::BRAND );
				$this->fail( 'Expected exception.' );
			} catch ( Api_Exception $e ) {
				$this->assertSame( Api_Exception::INVALID_RESPONSE, $e->reason() );
			}
		}
	}

	public function test_brand_must_be_a_uuid_and_no_request_is_made(): void {
		$paths = array();
		try {
			$this->client( array(), $paths )->list_articles( '../../etc' );
			$this->fail( 'Expected exception.' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( Api_Exception::NOT_FOUND, $e->reason() );
		}
		$this->assertSame( array(), $paths );
	}

	public function test_slug_is_percent_encoded(): void {
		$paths = array();
		$this->client(
			array(
				'title'    => 'T',
				'markdown' => 'M',
			),
			$paths
		)->get_article( self::BRAND, 'a/b ü?' );
		$this->assertSame( 'GET /public/articlefactory/brands/' . self::BRAND . '/articles/a%2Fb%20%C3%BC%3F.md', $paths[0] );
	}

	public function test_get_article_maps_and_validates(): void {
		$article = $this->client(
			array(
				'title'         => 'T',
				'markdown'      => '# M',
				'coverImageUrl' => 'https://x/y.jpg',
				'publishedAt'   => 'p',
			)
		)->get_article( self::BRAND, 's' );
		$this->assertSame(
			array(
				'title'           => 'T',
				'excerpt'         => '',
				'cover_image_url' => 'https://x/y.jpg',
				'published_at'    => 'p',
				'markdown'        => '# M',
			),
			$article
		);

		$this->expectException( Api_Exception::class );
		$this->client( array( 'title' => 'T' ) )->get_article( self::BRAND, 's' );
	}

	public function test_empty_slug_is_not_found(): void {
		$this->expectException( Api_Exception::class );
		$this->client( array() )->get_article( self::BRAND, '' );
	}

	public function test_quota_maps_and_rejects_non_int(): void {
		$this->assertSame(
			array(
				'used'         => 1,
				'cap'          => 4,
				'period_start' => 'a',
				'period_end'   => 'b',
			),
			$this->client(
				array(
					'used'        => 1,
					'cap'         => 4,
					'periodStart' => 'a',
					'periodEnd'   => 'b',
				)
			)->get_quota()
		);
		$this->expectException( Api_Exception::class );
		$this->client(
			array(
				'used'        => '1',
				'cap'         => 4,
				'periodStart' => 'a',
				'periodEnd'   => 'b',
			)
		)->get_quota();
	}
}
