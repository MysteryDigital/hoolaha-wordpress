<?php
/**
 * Markdown to native block markup, for the subset Hoolaha articles use.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Pure converter. Everything from the source is escaped; the caller still runs wp_kses_post.
 * Tables, setext headings and raw HTML are not supported and end up as escaped paragraphs.
 */
class Markdown_To_Blocks {

	private const LIST_ITEM = '/^(\s*)([-*+]|\d+[.)])\s+(.*)$/';
	private const HR        = '/^\s{0,3}([-*_])(\s*\1){2,}\s*$/';

	/**
	 * Convert markdown to serialized blocks.
	 *
	 * @param string $markdown Untrusted markdown.
	 */
	public function convert( string $markdown ): string {
		$markdown = str_replace( array( "\r\n", "\r", "\x1a" ), array( "\n", "\n", '' ), $markdown );
		$lines    = explode( "\n", $markdown );
		$blocks   = array();
		$count    = count( $lines );
		$i        = 0;

		while ( $i < $count ) {
			$line = $lines[ $i ];

			if ( '' === trim( $line ) ) {
				++$i;
			} elseif ( preg_match( '/^\s{0,3}(`{3,}|~{3,})\s*([\w+#.-]*)/', $line, $fence ) ) {
				$code  = array();
				$close = '/^\s{0,3}' . $fence[1][0] . '{' . strlen( $fence[1] ) . ',}\s*$/';
				for ( ++$i; $i < $count && ! preg_match( $close, $lines[ $i ] ); ++$i ) {
					$code[] = $lines[ $i ];
				}
				++$i;
				// Closing fence; an unclosed one runs to the end.
				$blocks[] = $this->block( 'code', '<pre class="wp-block-code"><code>' . esc_html( implode( "\n", $code ) ) . '</code></pre>' );
			} elseif ( preg_match( '/^\s{0,3}(#{1,6})\s+(.*?)(?:\s+#+)?\s*$/', $line, $m ) ) {
				$level    = strlen( $m[1] );
				$attrs    = 2 === $level ? array() : array( 'level' => $level );
				$blocks[] = $this->block( 'heading', "<h{$level} class=\"wp-block-heading\">" . $this->inline( $m[2] ) . "</h{$level}>", $attrs );
				++$i;
			} elseif ( preg_match( self::HR, $line ) ) {
				$blocks[] = $this->block( 'separator', '<hr class="wp-block-separator has-alpha-channel-opacity"/>' );
				++$i;
			} elseif ( preg_match( '/^\s{0,3}>/', $line ) ) {
				$quote = array();
				for ( ; $i < $count && preg_match( '/^\s{0,3}>\s?(.*)$/', $lines[ $i ], $m ); ++$i ) {
					$quote[] = $m[1];
				}
				$inner    = implode( "\n", array_map( fn( $p ) => $this->paragraph( $p ), array_filter( (array) preg_split( '/\n\s*\n/', trim( implode( "\n", $quote ) ) ), 'is_string' ) ) );
				$blocks[] = $this->block( 'quote', '<blockquote class="wp-block-quote">' . $inner . '</blockquote>' );
			} elseif ( preg_match( self::LIST_ITEM, $line ) ) {
				$items = array();
				for ( ; $i < $count; ++$i ) {
					// A thematic break such as '- - -' also looks like an item; the break wins.
					if ( preg_match( self::LIST_ITEM, $lines[ $i ], $m ) && ! preg_match( self::HR, $lines[ $i ] ) ) {
						$items[] = array( strlen( str_replace( "\t", '    ', $m[1] ) ), ctype_digit( $m[2][0] ), $m[3], (int) $m[2] );
					} elseif ( '' === trim( $lines[ $i ] ) ) {
						// A loose list: blank lines between items do not end it.
						$next = $i;
						while ( $next < $count && '' === trim( $lines[ $next ] ) ) {
							++$next;
						}
						if ( $next >= $count || ! preg_match( self::LIST_ITEM, $lines[ $next ] ) || preg_match( self::HR, $lines[ $next ] ) ) {
							break;
						}
						$i = $next - 1;
					} elseif ( preg_match( '/^\s+\S/', $lines[ $i ] ) && ! $this->starts_block( $lines[ $i ] ) ) {
						// An indented line continues the item above.
						$last = array_key_last( $items );
						if ( null !== $last ) {
							$items[ $last ][2] .= ' ' . trim( $lines[ $i ] );
						}
					} else {
						break;
					}//end if
				}//end for
				$total = count( $items );
				for ( $pos = 0; $pos < $total; ) {
					$blocks[] = $this->list_block( $items, $pos );
				}
			} else {
				$para = array();
				for ( ; $i < $count && '' !== trim( $lines[ $i ] ) && ! $this->starts_block( $lines[ $i ] ); ++$i ) {
					$para[] = trim( $lines[ $i ] );
				}
				if ( ! $para ) {
					// Guard against an endless loop if starts_block() and the branches above ever disagree.
					$para[] = trim( $lines[ $i++ ] );
				}
				$blocks[] = $this->paragraph( implode( "\n", $para ) );
			}//end if
		}//end while

		return implode( "\n\n", $blocks );
	}

	/**
	 * Whether a line ends the paragraph above it.
	 *
	 * @param string $line Source line.
	 */
	private function starts_block( string $line ): bool {
		return (bool) preg_match( '/^\s{0,3}(`{3,}|~{3,}|#{1,6}\s|>)/', $line ) || preg_match( self::HR, $line ) || preg_match( self::LIST_ITEM, $line );
	}

	/**
	 * Build a list (and nested lists) from consecutive items.
	 *
	 * @param list<array{0: int, 1: bool, 2: string, 3: int}> $items  Indent, ordered, text, number.
	 * @param int                                             $pos    Read position, advanced.
	 */
	private function list_block( array $items, int &$pos ): string {
		$indent  = $items[ $pos ][0];
		$ordered = $items[ $pos ][1];
		$tag     = $ordered ? 'ol' : 'ul';
		$html    = '';
		$total   = count( $items );
		$start   = $items[ $pos ][3];

		while ( $pos < $total && $items[ $pos ][0] >= $indent ) {
			if ( $items[ $pos ][0] > $indent ) {
				// Deeper than the list we are in: no parent item to nest into, treat as same level.
				$items[ $pos ][0] = $indent;
			}
			$text = $this->inline( $items[ $pos ][2] );
			++$pos;
			$nested = '';
			if ( $pos < $total && $items[ $pos ][0] > $indent ) {
				$nested = $this->list_block( $items, $pos );
			}
			$html .= $this->block( 'list-item', '<li>' . $text . $nested . '</li>' );
			if ( $pos < $total && $items[ $pos ][0] === $indent && $items[ $pos ][1] !== $ordered ) {
				break;
				// A marker type change at the same level starts a new list.
			}
		}

		$attrs = $ordered ? array( 'ordered' => true ) : array();
		if ( $ordered && $start > 1 ) {
			$attrs['start'] = $start;
		}
		$open = $ordered && $start > 1 ? " start=\"{$start}\"" : '';
		return $this->block( 'list', "<{$tag}{$open} class=\"wp-block-list\">{$html}</{$tag}>", $attrs );
	}

	/**
	 * One paragraph block.
	 *
	 * @param string $text Raw paragraph text.
	 */
	private function paragraph( string $text ): string {
		return $this->block( 'paragraph', '<p>' . $this->inline( $text ) . '</p>' );
	}

	/**
	 * Wrap html in block comments.
	 *
	 * @param string               $name  Block name without the core/ prefix.
	 * @param string               $html  Inner html.
	 * @param array<string, mixed> $attrs Block attributes.
	 */
	private function block( string $name, string $html, array $attrs = array() ): string {
		$json = $attrs ? ' ' . wp_json_encode( $attrs ) : '';
		return "<!-- wp:{$name}{$json} -->\n{$html}\n<!-- /wp:{$name} -->";
	}

	/**
	 * Inline markup: code, links, images (as links, E6), bold, italic. Output is escaped.
	 *
	 * @param string $text Raw inline text.
	 */
	private function inline( string $text ): string {
		$held = array();
		// Fragments kept out of the escaping and emphasis passes.
		$hold = static function ( string $html ) use ( &$held ): string {
			$held[] = $html;
			return "\x1a" . ( count( $held ) - 1 ) . "\x1a";
		};

		$text = preg_replace_callback( '/(`+)(.+?)\1/s', fn( $m ) => $hold( '<code>' . esc_html( trim( $m[2] ) ) . '</code>' ), $text ) ?? '';
		// Images are not downloaded in v1: keep the alt text as a link.
		$text = preg_replace_callback(
			'/(!?)\[([^\]]*)\]\(\s*<?((?:[^()\s>]|\([^()\s>]*\))+)>?(?:\s+"[^"]*")?\s*\)/',
			function ( $m ) use ( $hold ) {
				$label = '' === $m[2] && '!' === $m[1] ? '' : $this->inline( $m[2] );
				$url   = $m[3];
				if ( ! preg_match( '#^(https?://|mailto:)#i', $url ) || '' === $label ) {
					return $hold( $label );
				}
				return $hold( '<a href="' . esc_url( $url ) . '">' . $label . '</a>' );
			},
			$text
		) ?? '';

		// A backslash before punctuation makes it literal; held so the emphasis pass skips it.
		$text = preg_replace_callback( '/\\\\([\\\\`*_{}\[\]()#+.!<>~|-])/', fn( $m ) => $hold( esc_html( $m[1] ) ), $text ) ?? '';
		$text = esc_html( $text );
		$text = preg_replace( '/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/s', '<strong>$2</strong>', $text ) ?? '';
		$text = preg_replace( '/(?<![\w*])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![\w*])|(?<![\w])_(?=[^\s_])(.+?)(?<=[^\s_])_(?![\w])/s', '<em>$1$2</em>', $text ) ?? '';
		return preg_replace_callback( '/\x1a(\d+)\x1a/', static fn( $m ) => $held[ (int) $m[1] ] ?? '', $text ) ?? '';
	}
}
