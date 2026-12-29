<?php
/**
 * Articles_Api over Transport.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Api;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are fixed codes and are never printed raw; Activity\Explain writes the text people read.

/**
 * Maps Hoolaha JSON (camelCase) to the snake_case arrays of Articles_Api.
 */
class Articles_Client implements Articles_Api {

	/**
	 * Store the transport.
	 *
	 * @param Transport $transport Transport.
	 */
	public function __construct( private Transport $transport ) {}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $brand_id Brand UUID.
	 * @return list<array{slug: string, title: string, excerpt: string, cover_image_url: string|null, published_at: string|null}>
	 * @throws Api_Exception On failure or a malformed answer.
	 */
	public function list_articles( string $brand_id ): array {
		$data = $this->transport->request( 'GET', $this->brand_path( $brand_id ) . '/index.json' );
		if ( ! isset( $data['articles'] ) || ! is_array( $data['articles'] ) ) {
			throw new Api_Exception( Api_Exception::INVALID_RESPONSE );
		}
		$list = array();
		foreach ( $data['articles'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['slug'], $item['title'] ) || ! is_string( $item['slug'] ) || ! is_string( $item['title'] ) || '' === $item['slug'] ) {
				throw new Api_Exception( Api_Exception::INVALID_RESPONSE );
			}
			$list[] = array(
				'slug'            => $item['slug'],
				'title'           => $item['title'],
				'excerpt'         => self::text( $item, 'excerpt' ) ?? '',
				'cover_image_url' => self::text( $item, 'coverImageUrl' ),
				'published_at'    => self::text( $item, 'publishedAt' ),
			);
		}
		return $list;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $brand_id Brand UUID.
	 * @param string $slug     Slug.
	 * @return array{title: string, excerpt: string, cover_image_url: string|null, published_at: string|null, markdown: string}
	 * @throws Api_Exception On failure or a malformed answer.
	 */
	public function get_article( string $brand_id, string $slug ): array {
		if ( '' === $slug ) {
			throw new Api_Exception( Api_Exception::NOT_FOUND );
		}
		$data = $this->transport->request( 'GET', $this->brand_path( $brand_id ) . '/articles/' . rawurlencode( $slug ) . '.md' );
		if ( ! isset( $data['title'], $data['markdown'] ) || ! is_string( $data['title'] ) || ! is_string( $data['markdown'] ) ) {
			throw new Api_Exception( Api_Exception::INVALID_RESPONSE );
		}
		return array(
			'title'           => $data['title'],
			'excerpt'         => self::text( $data, 'excerpt' ) ?? '',
			'cover_image_url' => self::text( $data, 'coverImageUrl' ),
			'published_at'    => self::text( $data, 'publishedAt' ),
			'markdown'        => $data['markdown'],
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array{used: int, cap: int, period_start: string, period_end: string}
	 * @throws Api_Exception On failure or a malformed answer.
	 */
	public function get_quota(): array {
		$data = $this->transport->request( 'GET', '/api/articlefactory/quota' );
		if ( ! isset( $data['used'], $data['cap'], $data['periodStart'], $data['periodEnd'] ) || ! is_int( $data['used'] ) || ! is_int( $data['cap'] ) || ! is_string( $data['periodStart'] ) || ! is_string( $data['periodEnd'] ) ) {
			throw new Api_Exception( Api_Exception::INVALID_RESPONSE );
		}
		return array(
			'used'         => $data['used'],
			'cap'          => $data['cap'],
			'period_start' => $data['periodStart'],
			'period_end'   => $data['periodEnd'],
		);
	}

	/**
	 * Path of a brand's public area; refuses anything that is not a UUID.
	 *
	 * @param string $brand_id Brand ID.
	 * @throws Api_Exception NOT_FOUND for a malformed ID.
	 */
	private function brand_path( string $brand_id ): string {
		if ( ! wp_is_uuid( $brand_id ) ) {
			throw new Api_Exception( Api_Exception::NOT_FOUND );
		}
		return '/public/articlefactory/brands/' . rawurlencode( $brand_id );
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
