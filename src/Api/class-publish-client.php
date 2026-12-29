<?php
/**
 * Publish_Api over Transport.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Api;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are fixed codes and are never printed raw; Activity\Explain writes the text people read.

/**
 * Maps Hoolaha JSON (camelCase) to the snake_case arrays of Publish_Api.
 */
class Publish_Client implements Publish_Api {

	/**
	 * Store the transport.
	 *
	 * @param Transport $transport Transport.
	 */
	public function __construct( private Transport $transport ) {}

	/**
	 * {@inheritDoc}
	 *
	 * @return list<array{brand_id: string, platform: string, display_handle: string}>
	 * @throws Api_Exception On failure or a malformed answer.
	 */
	public function list_channels(): array {
		$data = $this->transport->request( 'GET', '/api/publish/v1/channels' );
		if ( ! isset( $data['channels'] ) || ! is_array( $data['channels'] ) ) {
			throw new Api_Exception( Api_Exception::INVALID_RESPONSE );
		}
		$list = array();
		foreach ( $data['channels'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['brandId'], $item['platform'] ) || ! is_string( $item['brandId'] ) || ! is_string( $item['platform'] ) ) {
				throw new Api_Exception( Api_Exception::INVALID_RESPONSE );
			}
			$list[] = array(
				'brand_id'       => $item['brandId'],
				'platform'       => $item['platform'],
				'display_handle' => self::text( $item, 'displayHandle' ) ?? '',
			);
		}
		return $list;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string      $idempotency_key Key.
	 * @param string      $brand_id        Brand.
	 * @param string      $text            Text.
	 * @param string[]    $platforms       Platforms.
	 * @param string|null $language        Language.
	 * @return array{post_id: string, status: string, channels: list<array{platform: string, status: string, platform_post_id: string|null, published_at: string|null, error_code: string|null, error_message: string|null, retryable: bool, reason: string|null}>}
	 * @throws Api_Exception On failure or a malformed answer.
	 */
	public function submit_post( string $idempotency_key, string $brand_id, string $text, array $platforms, ?string $language = null ): array {
		if ( ! wp_is_uuid( $brand_id ) ) {
			throw new Api_Exception( Api_Exception::NOT_FOUND );
		}
		// Hoolaha answers 400 for these anyway; refusing here saves a call and keeps headers clean.
		if ( 1 !== preg_match( '/^[\x20-\x7e]{1,128}\z/', $idempotency_key ) || '' === trim( $text ) || count( $platforms ) < 1 || count( $platforms ) > 10 ) {
			throw new Api_Exception( Api_Exception::REJECTED );
		}
		$body = array(
			'brandId'   => $brand_id,
			'text'      => $text,
			'platforms' => array_values( $platforms ),
		);
		if ( null !== $language ) {
			$body['language'] = $language;
		}
		return $this->result( $this->transport->request( 'POST', '/api/publish/v1/posts', $body, array( 'Idempotency-Key' => $idempotency_key ) ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $post_id Hoolaha post ID.
	 * @return array{post_id: string, status: string, channels: list<array{platform: string, status: string, platform_post_id: string|null, published_at: string|null, error_code: string|null, error_message: string|null, retryable: bool, reason: string|null}>}
	 * @throws Api_Exception On failure or a malformed answer.
	 */
	public function get_post( string $post_id ): array {
		if ( '' === $post_id ) {
			throw new Api_Exception( Api_Exception::NOT_FOUND );
		}
		return $this->result( $this->transport->request( 'GET', '/api/publish/v1/posts/' . rawurlencode( $post_id ) ) );
	}

	/**
	 * Validate and convert a post body.
	 *
	 * @param array<string, mixed> $data Decoded body.
	 * @return array{post_id: string, status: string, channels: list<array{platform: string, status: string, platform_post_id: string|null, published_at: string|null, error_code: string|null, error_message: string|null, retryable: bool, reason: string|null}>}
	 * @throws Api_Exception INVALID_RESPONSE when the shape is wrong.
	 */
	private function result( array $data ): array {
		if ( ! isset( $data['postId'], $data['status'], $data['channels'] ) || ! is_string( $data['postId'] ) || ! in_array( $data['status'], array( 'queued', 'posted', 'partial', 'failed' ), true ) || ! is_array( $data['channels'] ) ) {
			throw new Api_Exception( Api_Exception::INVALID_RESPONSE );
		}
		$channels = array();
		foreach ( $data['channels'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['platform'], $item['status'] ) || ! is_string( $item['platform'] ) || ! is_string( $item['status'] ) ) {
				throw new Api_Exception( Api_Exception::INVALID_RESPONSE );
			}
			$channels[] = array(
				'platform'         => $item['platform'],
				'status'           => $item['status'],
				'platform_post_id' => self::text( $item, 'platformPostId' ),
				'published_at'     => self::text( $item, 'publishedAt' ),
				'error_code'       => self::text( $item, 'errorCode' ),
				'error_message'    => self::text( $item, 'errorMessage' ),
				'retryable'        => true === ( $item['retryable'] ?? false ),
				'reason'           => self::text( $item, 'reason' ),
			);
		}
		return array(
			'post_id'  => $data['postId'],
			'status'   => $data['status'],
			'channels' => $channels,
		);
	}

	/**
	 * A string field, or null when missing or not a string.
	 *
	 * @param array<mixed> $data Source.
	 * @param string       $key  Field.
	 */
	private static function text( array $data, string $key ): ?string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : null;
	}
}
