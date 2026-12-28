<?php

declare(strict_types=1);

namespace Laws;

use Hoolaha\Import\Markdown_To_Blocks;
use Laws\Support\Fake_Hoolaha;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L05: markdown to blocks (B3, E5). Stateless: one action builds structured markdown from random
 * parts and check() judges the output of the converter alone.
 */
final class MarkdownToBlocksLaw extends Law
{
    private const SLOTS = 8;
    private const KINDS = ['paragraph', 'heading', 'bullets', 'numbers', 'quote', 'code', 'rule', 'image', 'link', 'emphasis', 'hostile', 'hostile_heading', 'hostile_list', 'hostile_quote', 'inline_code', 'continued_item', 'nested_list'];
    private const WORDS = ['alpha', 'beta', 'gamma', 'Zeta9', 'naïve', 'café', 'snake_case_word', '2*3*4', 'a_b_c', '100%', 'x'];
    private const URLS = ['https://example.com/a?b=1&c=2', 'http://example.com/plain', 'mailto:me@example.com', 'javascript:alert(1)', 'data:text/html;base64,PHNjcmlwdD4=', 'ftp://example.com/f', '/relative/path', 'https://example.com/a"onmouseover="x', 'https://example.com/(paren)'];
    private const BLOCKS = ['paragraph', 'heading', 'list', 'list-item', 'quote', 'code', 'separator'];

    private Plugin_Fixture $fx;

    private string $markdown = '';

    private string $output = '';

    private string $noise = '';

    private string $noise_output = '';

    /** @var list<string> text that a reader of the post must still be able to see */
    private array $texts = [];

    /** @var array<string, int> */
    private array $counts = [];

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->counts = [];
        $this->texts = [];
        $this->output = $this->noise_output = $this->markdown = '';
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        $inputs = ['noise' => Gen::string()];
        for ($i = 0; $i < self::SLOTS; $i++) {
            $inputs["kind{$i}"] = Gen::choice(self::KINDS);
            $inputs["a{$i}"] = Gen::int(0, 99);
            $inputs["b{$i}"] = Gen::int(0, 99);
        }

        return [
            $this->action('convert', $inputs, function (string $noise, mixed ...$slots): void {
                $this->texts = [];
                $this->counts = ['heading' => 0, 'code' => 0, 'separator' => 0, 'quote' => 0, 'list-item' => 0];
                $parts = [];
                for ($i = 0; $i < self::SLOTS; $i++) {
                    $part = $this->part((string) $slots[$i * 3], (int) $slots[$i * 3 + 1], (int) $slots[$i * 3 + 2]);
                    if ($part !== '') {
                        $parts[] = $part;
                    }
                }
                $this->markdown = implode("\n\n", $parts) . "\n";
                $this->noise = $noise;
                $converter = new Markdown_To_Blocks();
                $this->output = $converter->convert($this->markdown);
                $this->noise_output = $converter->convert($noise);
                // Not an input of the model: determinism is a rule of its own.
                $this->assertSame($this->output, (new Markdown_To_Blocks())->convert($this->markdown), 'The same markdown must always give the same blocks.');
                $this->assertSame($this->noise_output, $converter->convert($noise), 'The same markdown must always give the same blocks, also on a reused converter.');
            }),
        ];
    }

    private function word(int $n): string
    {
        return self::WORDS[$n % count(self::WORDS)];
    }

    private function hostile(int $n): string
    {
        return Fake_Hoolaha::HOSTILE[$n % count(Fake_Hoolaha::HOSTILE)];
    }

    private function see(string $text): void
    {
        $this->texts[] = $text;
    }

    private function part(string $kind, int $a, int $b): string
    {
        $w1 = $this->word($a);
        $w2 = $this->word($b);
        switch ($kind) {
            case 'paragraph':
                $this->see($w1);
                $this->see($w2);
                return "{$w1} {$w2} again\nsecond line {$w1}";
            case 'heading':
                $this->see($w1);
                ++$this->counts['heading'];
                return str_repeat('#', 1 + $a % 6) . " {$w1} {$w2}";
            case 'bullets':
            case 'numbers':
                $items = [];
                foreach ([$w1, $w2, "{$w1} {$w2}"] as $n => $text) {
                    $this->see($text);
                    ++$this->counts['list-item'];
                    $items[] = ($kind === 'bullets' ? '-' : ($n + 1) . '.') . ' ' . $text;
                }
                return implode("\n", $items);
            case 'quote':
                $this->see($w1);
                $this->see($w2);
                ++$this->counts['quote'];
                return "> {$w1}\n> {$w2}";
            case 'code':
                $code = $this->hostile($a);
                $this->see($code);
                ++$this->counts['code'];
                return "```php\n{$w1}();\n{$code}\n```";
            case 'rule':
                ++$this->counts['separator'];
                return ['---', '***', '___', '- - -'][$a % 4];
            case 'image':
                $this->see($w1);
                return "![{$w1}](" . self::URLS[$b % count(self::URLS)] . ')';
            case 'link':
                $this->see($w1);
                $this->see($w2);
                return "See [{$w1}](" . self::URLS[$b % count(self::URLS)] . ") and [{$w2}](<" . self::URLS[$a % count(self::URLS)] . '>).';
            case 'emphasis':
                $this->see($w1);
                $this->see($w2);
                $this->see('code');
                return "**{$w1}** and *{$w2}* and _{$w1}_ and __{$w2}__ and `code` end";
            case 'hostile':
                $this->see($this->hostile($a));
                $this->see($w1);
                return "{$w1} " . $this->hostile($a) . ' ' . $this->hostile($b);
            case 'inline_code':
                // Code spans are held out of the escaping pass, so they need their own hostile input.
                $this->see($this->hostile($a));
                $this->see($w1);
                return "{$w1} `" . $this->hostile($a) . '` end';
            case 'continued_item':
                $this->see("{$w1} {$w2}");
                ++$this->counts['list-item'];
                return "- {$w1}\n  {$w2}";
            case 'nested_list':
                $this->see($w1);
                $this->see($w2);
                $this->counts['list-item'] += 2;
                return "- {$w1}\n  - {$w2}";
            case 'hostile_heading':
                $this->see($this->hostile($a));
                ++$this->counts['heading'];
                return '## ' . $this->hostile($a);
            case 'hostile_list':
                $this->see($this->hostile($a));
                ++$this->counts['list-item'];
                return '* ' . $this->hostile($a);
            default:
                $this->see($this->hostile($a));
                ++$this->counts['quote'];
                return '> ' . $this->hostile($a);
        }
    }

    protected function check(): void
    {
        if ($this->counts === []) {
            return; // Before the first call there is nothing to judge.
        }
        $this->assert_safe_and_well_formed($this->output, 'the structured article');
        $this->assert_safe_and_well_formed($this->noise_output, 'arbitrary text');

        // B3: no visible text is lost on the way to blocks.
        $visible = $this->normalise($this->visible_text($this->output));
        foreach ($this->texts as $text) {
            $this->assertStringContainsString($this->normalise(html_entity_decode($text, ENT_QUOTES | ENT_HTML5)), $visible, "B3: the text \"{$text}\" must still be visible after conversion.\nMarkdown:\n{$this->markdown}\nBlocks:\n{$this->output}");
        }

        // B3: every markdown construct becomes its own native block.
        foreach (['heading', 'code', 'separator', 'quote', 'list-item'] as $block) {
            $this->assertSame($this->counts[$block], preg_match_all('/<!-- wp:' . $block . ' /', $this->output), "B3: the number of {$block} blocks must equal the markdown constructs.\nMarkdown:\n{$this->markdown}\nBlocks:\n{$this->output}");
        }
        $this->assertDoesNotMatchRegularExpression('#<(img|a)\b[^>]*\bsrc=#i', $this->output, 'B3/E6: images are not hotlinked.');
    }

    private function visible_text(string $blocks): string
    {
        $text = (string) preg_replace('/<!--.*?-->/s', '', $blocks);
        $text = (string) preg_replace('/<[^>]*>/', '', $text);
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
    }

    private function normalise(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function assert_safe_and_well_formed(string $html, string $what): void
    {
        $label = "Input: {$what}.\nBlocks:\n{$html}";

        // Balanced block comments, properly nested, only the blocks the converter knows, valid attributes.
        $stack = [];
        preg_match_all('/<!--(.*?)-->/s', $html, $comments);
        foreach ($comments[1] as $inner) {
            $this->assertMatchesRegularExpression('#^ (/?)wp:([a-z-]+)(?: (\{.*\}))? $#s', $inner, "E5: only well-formed block comments may appear, found <!--{$inner}-->.\n{$label}");
            preg_match('#^ (/?)wp:([a-z-]+)(?: (\{.*\}))? $#s', $inner, $m);
            $this->assertContains($m[2], self::BLOCKS, "E5: unknown block wp:{$m[2]}.\n{$label}");
            if (isset($m[3])) {
                $this->assertIsArray(json_decode($m[3], true), "Block attributes must be valid JSON: {$m[3]}.\n{$label}");
            }
            if ($m[1] === '') {
                $stack[] = $m[2];
            } else {
                $this->assertSame(array_pop($stack), $m[2], "E5: block comments must be balanced and nested.\n{$label}");
            }
        }
        $this->assertSame([], $stack, "E5: every block must be closed.\n{$label}");

        // E5: apart from block comments the output has only a small set of tags with safe attributes.
        $rest = (string) preg_replace('/<!--.*?-->/s', '', $html);
        $allowed = '(?:p|h[1-6]|ul|ol|li|blockquote|pre|code|hr|a|strong|em)';
        $rest = (string) preg_replace_callback(
            '#<(/?)(' . $allowed . ')((?:\s+(?:class|href|start)="[^"<>]*")*)\s*/?>#',
            function (array $m) use ($label): string {
                preg_match_all('/\s+(class|href|start)="([^"]*)"/', $m[3], $attrs, PREG_SET_ORDER);
                foreach ($attrs as $attr) {
                    if ($attr[1] === 'href') {
                        $this->assertSame('a', $m[2], "E5: href only on links.\n{$label}");
                        $this->assertMatchesRegularExpression('#^(https?://|mailto:)#i', html_entity_decode($attr[2]), "E5: a link may only point to http, https or mailto, not {$attr[2]}.\n{$label}");
                    } elseif ($attr[1] === 'class') {
                        $this->assertMatchesRegularExpression('/^wp-block-[a-z -]*$|^wp-block-separator has-alpha-channel-opacity$/', $attr[2], "E5: unexpected class {$attr[2]}.\n{$label}");
                    } else {
                        $this->assertMatchesRegularExpression('/^\d+$/', $attr[2], "Start must be a number.\n{$label}");
                    }
                }
                return '';
            },
            $rest
        );
        $this->assertDoesNotMatchRegularExpression('/[<>]/', $rest, "E5: any other angle bracket would be an unknown or malformed tag, script, iframe or event handler, never escaped text.\n{$label}");
        $this->assertDoesNotMatchRegularExpression('/<\s*(script|iframe|object|embed)/i', $html, "E5: no active element.\n{$label}");
    }

    protected function runs(): int
    {
        return 300;
    }

    protected function maxActions(): int
    {
        return 3;
    }
}
