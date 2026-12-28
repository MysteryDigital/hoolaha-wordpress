<?php
/**
 * Tests for Notices.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Admin\Notices;
use Hoolaha\Connection\Connection_Status;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoticesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			array(
				'esc_html__' => static fn( $v ) => $v,
				'esc_url'    => static fn( $v ) => $v,
				'admin_url'  => static fn( $v ) => 'https://site.test/wp-admin/' . $v,
			)
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function render( bool $can, ?string $screen_id, string $state ): string {
		Functions\when( 'current_user_can' )->justReturn( $can );
		Functions\when( 'get_current_screen' )->justReturn( null === $screen_id ? null : (object) array( 'id' => $screen_id ) );
		$status = $this->createStub( Connection_Status::class );
		$status->method( 'state' )->willReturn( $state );
		ob_start();
		( new Notices( $status ) )->render();
		return (string) ob_get_clean();
	}

	public function test_revoked_key_notice_on_posts_list_links_to_settings(): void {
		$html = $this->render( true, 'edit-post', Connection_Status::UNAUTHORIZED );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'options-general.php?page=hoolaha', $html );
	}

	/**
	 * @return array<string, array{bool, ?string, string}>
	 */
	public static function silent_cases(): array {
		return array(
			'editor cannot see it'      => array( false, 'edit-post', Connection_Status::UNAUTHORIZED ),
			'wrong screen'              => array( true, 'dashboard', Connection_Status::UNAUTHORIZED ),
			'no screen'                 => array( true, null, Connection_Status::UNAUTHORIZED ),
			'connected'                 => array( true, 'edit-post', Connection_Status::CONNECTED ),
			'unreachable is not revoke' => array( true, 'edit-post', Connection_Status::UNREACHABLE ),
			'welcome only on plugins'   => array( true, 'edit-post', Connection_Status::NONE ),
		);
	}

	#[DataProvider( 'silent_cases' )]
	public function test_no_notice( bool $can, ?string $screen, string $state ): void {
		$this->assertSame( '', $this->render( $can, $screen, $state ) );
	}

	public function test_welcome_notice_on_plugins_list_when_not_connected(): void {
		$this->assertStringContainsString( 'notice-info', $this->render( true, 'plugins', Connection_Status::NONE ) );
	}
}
