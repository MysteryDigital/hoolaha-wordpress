<?php
/**
 * Tests for the status to reason mapping.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Api;

use Hoolaha\Api\Api_Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiExceptionTest extends TestCase {

	/** @return array<string, array{int, string, string, bool}> */
	public static function cases(): array {
		return array(
			'401'           => array( 401, '', Api_Exception::UNAUTHORIZED, false ),
			'403'           => array( 403, '', Api_Exception::FORBIDDEN_SCOPE, false ),
			'404'           => array( 404, 'post_not_found', Api_Exception::NOT_FOUND, false ),
			'409'           => array( 409, 'idempotency_key_reuse', Api_Exception::CONFLICT, false ),
			'422'           => array( 422, 'channel_not_connected', Api_Exception::REJECTED, false ),
			'429 plain'     => array( 429, '', Api_Exception::RATE_LIMITED, true ),
			'429 daily cap' => array( 429, 'publish_quota_exceeded', Api_Exception::QUOTA_EXCEEDED, false ),
			'503'           => array( 503, 'publishing_disabled', Api_Exception::UNREACHABLE, true ),
			'500'           => array( 500, '', Api_Exception::UNREACHABLE, true ),
		);
	}

	#[DataProvider( 'cases' )]
	public function test_status_maps_to_reason( int $status, string $code, string $reason, bool $retryable ): void {
		$e = Api_Exception::from_response( $status, $code );
		$this->assertSame( $reason, $e->reason() );
		$this->assertSame( $retryable, $e->is_retryable() );
		$this->assertSame( $code, $e->error_code() );
	}
}
