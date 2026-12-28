<?php
/**
 * Tests for the markdown converter.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Tests\Unit\Import;

require_once __DIR__ . '/wp-stubs.php';

use Brain\Monkey;
use Brain\Monkey\Functions;
use Hoolaha\Import\Markdown_To_Blocks;
use PHPUnit\Framework\TestCase;

final class MarkdownToBlocksTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			array(
				'esc_html'       => static fn( $v ) => htmlspecialchars( $v, ENT_QUOTES ),
				'esc_url'        => static fn( $v ) => htmlspecialchars( $v, ENT_QUOTES ),
				'wp_json_encode' => static fn( $v ) => json_encode( $v ),
			)
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function convert( string $md ): string {
		return ( new Markdown_To_Blocks() )->convert( $md );
	}

	public function test_empty_input_gives_empty_output(): void {
		$this->assertSame( '', $this->convert( " \n\n" ) );
	}

	public function test_paragraph_joins_soft_breaks(): void {
		$this->assertSame( "<!-- wp:paragraph -->\n<p>one\ntwo</p>\n<!-- /wp:paragraph -->", $this->convert( "one\ntwo" ) );
	}

	public function test_heading_levels(): void {
		$out = $this->convert( "## Two\n\n### Three ###\n\n# One" );
		$this->assertStringContainsString( "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Two</h2>", $out );
		$this->assertStringContainsString( '<!-- wp:heading {"level":3} -->', $out );
		$this->assertStringContainsString( '>Three</h3>', $out );
		$this->assertStringContainsString( '<!-- wp:heading {"level":1} -->', $out );
	}

	public function test_inline_formatting(): void {
		$out = $this->convert( 'a **b** *c* _d_ `e<f>` snake_case_name' );
		$this->assertStringContainsString( '<strong>b</strong> <em>c</em> <em>d</em> <code>e&lt;f&gt;</code> snake_case_name', $out );
	}

	public function test_bold_italic_inside_code_stays_literal(): void {
		$this->assertStringContainsString( '<code>**x**</code>', $this->convert( '`**x**`' ) );
	}

	public function test_link_keeps_https_and_formats_label(): void {
		$out = $this->convert( 'see [the **docs**](https://example.com/a?b=1&c=2)' );
		$this->assertStringContainsString( '<a href="https://example.com/a?b=1&amp;c=2">the <strong>docs</strong></a>', $out );
	}

	public function test_dangerous_link_schemes_become_text(): void {
		$out = $this->convert( '[x](javascript:alert(1)) [y](data:text/html;base64,AAA)' );
		$this->assertStringNotContainsString( '<a ', $out );
		$this->assertStringContainsString( '<p>x', $out );
	}

	public function test_image_becomes_link_to_alt_text(): void {
		$out = $this->convert( '![A chart](https://cdn.example.com/c.png)' );
		$this->assertStringContainsString( '<a href="https://cdn.example.com/c.png">A chart</a>', $out );
		$this->assertStringNotContainsString( '<img', $out );
	}

	public function test_image_without_alt_is_dropped(): void {
		$this->assertStringNotContainsString( 'cdn', $this->convert( '![](https://cdn.example.com/c.png)' ) );
	}

	public function test_hostile_html_is_escaped(): void {
		$out = $this->convert( "<script>alert(1)</script>\n\n<img src=x onerror=alert(1)>" );
		$this->assertStringNotContainsString( '<script', $out );
		$this->assertStringNotContainsString( '<img', $out );
		$this->assertStringContainsString( '&lt;script&gt;', $out );
	}

	public function test_placeholder_character_in_input_cannot_forge_a_fragment(): void {
		$out = $this->convert( "`code` \x1a0\x1a" );
		$this->assertSame( 1, substr_count( $out, '<code>' ) );
	}

	public function test_unordered_and_ordered_lists(): void {
		$ul = $this->convert( "- a\n* b" );
		$this->assertStringContainsString( '<ul class="wp-block-list">', $ul );
		$this->assertSame( 2, substr_count( $ul, '<!-- wp:list-item -->' ) );

		$ol = $this->convert( "1. a\n2. b" );
		$this->assertStringContainsString( '<!-- wp:list {"ordered":true} -->', $ol );
		$this->assertStringContainsString( '<ol class="wp-block-list">', $ol );
	}

	public function test_loose_and_continued_lists_stay_one_list_and_keep_their_numbers(): void {
		$out = $this->convert( "3. one\n   more\n\n4. two" );
		$this->assertSame( 1, substr_count( $out, '<!-- wp:list ' ) );
		$this->assertStringContainsString( '{"ordered":true,"start":3}', $out );
		$this->assertStringContainsString( '<li>one more</li>', $out );
		$this->assertSame( 2, substr_count( $this->convert( "- a\n\n- b" ), '<!-- wp:list-item -->' ) );
		$this->assertSame( 1, substr_count( $this->convert( "- a\n\nafter" ), '<!-- wp:list ' ), 'a paragraph still ends the list' );
	}

	public function test_link_with_parentheses_and_escaped_characters(): void {
		$out = $this->convert( 'See [Foo](https://en.wikipedia.org/wiki/Foo_(bar)) and \\*plain\\*.' );
		$this->assertStringContainsString( 'href="https://en.wikipedia.org/wiki/Foo_(bar)"', $out );
		$this->assertStringContainsString( '*plain*', $out );
		$this->assertStringNotContainsString( '<em>', $out );
	}

	public function test_nested_list(): void {
		$out = $this->convert( "- a\n  - a1\n  - a2\n- b" );
		$this->assertSame( 2, substr_count( $out, '<!-- wp:list -->' ) );
		$this->assertMatchesRegularExpression( '#<li>a<!-- wp:list -->.*a1.*a2.*<!-- /wp:list --></li>#s', $out );
		$this->assertStringContainsString( '<li>b</li>', $out );
	}

	public function test_orphan_indented_first_item_does_not_loop(): void {
		$out = $this->convert( "  - a\n- b" );
		$this->assertSame( 2, substr_count( $out, '<!-- wp:list-item -->' ) );
	}

	public function test_fenced_code_is_escaped_and_unformatted(): void {
		$out = $this->convert( "```php\n<?php echo **x**;\n```\nafter" );
		$this->assertStringContainsString( '<pre class="wp-block-code"><code>&lt;?php echo **x**;</code></pre>', $out );
		$this->assertStringContainsString( '<p>after</p>', $out );
	}

	public function test_unclosed_fence_runs_to_the_end(): void {
		$out = $this->convert( "```\nline1\nline2" );
		$this->assertStringContainsString( "line1\nline2</code>", $out );
	}

	public function test_blockquote_and_separator(): void {
		$out = $this->convert( "> quoted *text*\n>\n> second\n\n---" );
		$this->assertStringContainsString( '<!-- wp:quote -->', $out );
		$this->assertStringContainsString( '<p>quoted <em>text</em></p>', $out );
		$this->assertStringContainsString( '<p>second</p>', $out );
		$this->assertStringContainsString( '<!-- wp:separator -->', $out );
	}

	public function test_block_ends_a_paragraph(): void {
		$out = $this->convert( "intro\n## Head\n- item" );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $out );
		$this->assertStringContainsString( '<!-- wp:heading -->', $out );
		$this->assertStringContainsString( '<!-- wp:list -->', $out );
	}

	public function test_table_stays_a_paragraph(): void {
		$out = $this->convert( "| a | b |\n|---|---|\n| 1 | 2 |" );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $out );
	}

	public function test_windows_line_endings(): void {
		$this->assertSame( $this->convert( "a\n\nb" ), $this->convert( "a\r\n\r\nb" ) );
	}

	public function test_unicode_survives(): void {
		$this->assertStringContainsString( '<p>Café 日本語 — ok</p>', $this->convert( 'Café 日本語 — ok' ) );
	}

	public function test_a_spaced_thematic_break_after_a_list_is_a_separator_not_an_item(): void {
		foreach ( array( '- - -', '* * *' ) as $rule ) {
			$out = $this->convert( "- a\n- b\n\n{$rule}\n" );
			$this->assertSame( 2, substr_count( $out, '<li>' ), $rule );
			$this->assertSame( 2, substr_count( $out, 'wp:separator' ), $rule );
		}
	}
}
