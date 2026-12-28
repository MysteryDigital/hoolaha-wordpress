<?php
/**
 * Base for Share tests: Brain Monkey plus an in-memory post meta and option store.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Share;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Api\Publish_Api;
use Hoolaha\Connection\Connection_Status;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/wp-post-stub.php';

abstract class ShareTestCase extends TestCase {

	protected const BRAND = '11111111-1111-4111-8111-111111111111';

	/** @var array<int, array<string, mixed>> */
	protected array $meta = array();
	/** @var array<string, mixed> */
	protected array $options = array();
	/** @var list<array{int, string, array<int>}> */
	protected array $scheduled = array();

	/** @var list<array{string, array<int>}> */
	protected array $cleared = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 ); // phpcs:ignore
		}
		Functions\stubs(
			array(
				'sanitize_key'        => static fn( $v ) => is_scalar( $v ) ? preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) : '',
				'sanitize_text_field' => static fn( $v ) => trim( strip_tags( (string) $v ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions
				'wp_strip_all_tags'   => static fn( $v ) => strip_tags( (string) $v ), // phpcs:ignore WordPress.WP.AlternativeFunctions
				'absint'              => static fn( $v ) => abs( (int) $v ),
				'wp_unslash'          => static fn( $v ) => $v,
				'__'                  => static fn( $v ) => $v,
			)
		);
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( $id, $key ) {
				unset( $this->meta[ $id ][ $key ] );
				return true;
			}
		);
		Functions\when( 'metadata_exists' )->alias( fn( $type, $id, $key ) => isset( $this->meta[ $id ] ) && array_key_exists( $key, $this->meta[ $id ] ) );
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_types' )->justReturn(
			array(
				'post'       => (object) array( 'label' => 'Posts' ),
				'page'       => (object) array( 'label' => 'Pages' ),
				'attachment' => (object) array( 'label' => 'Media' ),
			)
		);
		Functions\when( 'is_object_in_taxonomy' )->alias( fn( $type ) => 'post' === $type );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->options[ 'transient_' . $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->options[ 'transient_' . $k ] = $v;
				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook, $args ) {
				$this->cleared[] = array( $hook, $args );
				return 1;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $when, $hook, $args ) {
				$this->scheduled[] = array( $when, $hook, $args );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	protected function connected( bool $share = true ): Connection_Status {
		$status = $this->createStub( Connection_Status::class );
		$status->method( 'share_enabled' )->willReturn( $share );
		return $status;
	}

	/**
	 * Fake Publish_Api: each call pops the next response (array result or exception).
	 *
	 * @param list<array<string, mixed>|\Throwable> $responses Queue.
	 * @param array<mixed>|\Throwable|null           $channels  Connected channels, null for LinkedIn and Bluesky, or the error the list call throws.
	 */
	protected function fake_api( array $responses, array|\Throwable|null $channels = null ): Publish_Api {
		// By default the brand of the tests has LinkedIn and Bluesky connected.
		$channels ??= array(
			array(
				'brand_id'       => self::BRAND,
				'platform'       => 'linkedin',
				'display_handle' => 'a',
			),
			array(
				'brand_id'       => self::BRAND,
				'platform'       => 'bluesky',
				'display_handle' => 'b',
			),
		);
		return new class( $responses, $channels ) implements Publish_Api {
			/** @var list<array{string, string, string, array<string>}> */
			public array $calls = array();

			public function __construct( private array $responses, private array|\Throwable $channels ) {}

			public function list_channels(): array {
				if ( $this->channels instanceof \Throwable ) {
					throw $this->channels;
				}
				return $this->channels;
			}

			public function submit_post( string $idempotency_key, string $brand_id, string $text, array $platforms, ?string $language = null ): array {
				$this->calls[] = array( $idempotency_key, $brand_id, $text, $platforms );
				$next          = array_shift( $this->responses );
				if ( $next instanceof \Throwable ) {
					throw $next;
				}
				return $next;
			}

			public function get_post( string $post_id ): array {
				throw new \LogicException( 'unused' );
			}
		};
	}

	/**
	 * One stored channel outcome.
	 *
	 * @param string      $platform Platform ID.
	 * @param string      $status   posted, failed or skipped.
	 * @param string|null $reason   Skip reason.
	 * @return array<string, mixed>
	 */
	protected function outcome( string $platform, string $status, ?string $reason = null ): array {
		return array(
			'platform'         => $platform,
			'status'           => $status,
			'platform_post_id' => null,
			'published_at'     => null,
			'error_code'       => null,
			'retryable'        => false,
			'reason'           => $reason,
		);
	}

	/**
	 * Stub the WordPress reads for one shareable post.
	 *
	 * @param array<string, mixed> $post status, password, type, public, title, excerpt, link, cats.
	 */
	protected function stub_post( int $id, array $post = array() ): void {
		$post += array(
			'status'   => 'publish',
			'password' => '',
			'type'     => 'post',
			'public'   => true,
			'title'    => 'Hello &amp; welcome',
			'excerpt'  => 'A <b>short</b> summary.',
			'link'     => 'https://example.test/hello/',
			'cats'     => array( 1 ),
		);
		Functions\when( 'get_post_status' )->justReturn( $post['status'] );
		Functions\when( 'get_post_field' )->justReturn( $post['password'] );
		Functions\when( 'get_post_type' )->justReturn( $post['type'] );
		Functions\when( 'get_post_type_object' )->justReturn( (object) array( 'public' => $post['public'] ) );
		Functions\when( 'get_the_title' )->justReturn( $post['title'] );
		Functions\when( 'get_the_excerpt' )->justReturn( $post['excerpt'] );
		Functions\when( 'get_permalink' )->justReturn( $post['link'] );
		Functions\when( 'wp_get_post_categories' )->justReturn( $post['cats'] );
	}
}
