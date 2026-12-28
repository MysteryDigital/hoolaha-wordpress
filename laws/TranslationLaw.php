<?php

declare(strict_types=1);

namespace Laws;

use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L14: every translatable string of the plugin follows the WordPress i18n rules and is in the .pot file.
 * Story D5. Reads the source with the PHP tokenizer, so it needs no WordPress.
 */
final class TranslationLaw extends Law
{
    /** Function => [index of the text domain argument, index of the context argument or null, plural]. */
    private const FUNCTIONS = [
        '__' => [1, null, false], '_e' => [1, null, false], 'esc_html__' => [1, null, false], 'esc_html_e' => [1, null, false],
        'esc_attr__' => [1, null, false], 'esc_attr_e' => [1, null, false],
        '_x' => [2, 1, false], '_ex' => [2, 1, false], 'esc_html_x' => [2, 1, false], 'esc_attr_x' => [2, 1, false],
        '_n' => [3, null, true], '_nx' => [4, 3, true],
    ];

    /** @var list<string>|null */
    private static ?array $files = null;

    /** @var array<string, list<array<string, mixed>>> */
    private static array $calls = [];

    /** @var array<string, true>|null */
    private static ?array $pot = null;

    /** @var list<array<string, mixed>> calls picked by the last action */
    private array $picked = [];

    protected function given(): void
    {
        $this->picked = [];
    }

    protected function actions(): array
    {
        $files = self::files();
        return [
            $this->action('pick_call', ['file' => Gen::int(0, count($files) - 1), 'call' => Gen::int(0, 10000)], function (int $file, int $call): void {
                $calls = self::calls_in(self::files()[$file]);
                if ($calls !== []) {
                    $this->picked = [$calls[$call % count($calls)]];
                }
            }),
            $this->action('pick_file', ['file' => Gen::int(0, count($files) - 1)], function (int $file): void {
                $this->picked = self::calls_in(self::files()[$file]);
                $this->assert_file_rules(self::files()[$file]);
            }),
        ];
    }

    protected function check(): void
    {
        $pot = self::pot();
        foreach ($this->picked as $c) {
            $where = "{$c['file']}:{$c['line']} {$c['fn']}()";
            $this->assertTrue($c['domain_literal'], "D5: the text domain must be a literal string ({$where}).");
            $this->assertSame('hoolaha', $c['domain'], "D5: the text domain must be 'hoolaha' ({$where}).");
            $this->assertNotNull($c['text'], "D5: the message must be a literal string, not a variable or concatenation ({$where}).");
            if ($c['text'] === null) {
                continue;
            }
            $placeholders = [];
            foreach ([$c['text'], $c['plural']] as $text) {
                if ($text !== null) {
                    preg_match_all('/%(?:(\d+)\$)?[bcdeEfFgGosuxX]/', preg_replace('/%%/', '', $text), $m, PREG_SET_ORDER);
                    $placeholders = array_merge($placeholders, $m);
                }
            }
            if ($placeholders !== []) {
                $this->assertTrue($c['translators'], "D5: a message with placeholders needs a /* translators: */ comment ({$where}).");
            }
            $single = array_filter($placeholders, static fn (array $m): bool => ($m[1] ?? '') === '');
            $this->assertFalse(count($placeholders) > 1 && $single !== [] && ! $c['plural'], "D5: more than one placeholder must be numbered (%1\$s) ({$where}).");
            $this->assertArrayHasKey(($c['context'] === null ? '' : $c['context'] . "\x04") . $c['text'], $pot, "D5: the message \"{$c['text']}\" is missing from languages/hoolaha.pot, run make-pot ({$where}).");
            if ($c['plural'] !== null) {
                $this->assertArrayHasKey(($c['context'] === null ? '' : $c['context'] . "\x04") . $c['text'] . "\x00" . $c['plural'], $pot, "D5: the plural form is missing from languages/hoolaha.pot ({$where}).");
            }
        }
        // A pick that finds nothing would make the law vacuous in a run; the whole tree must hold calls.
        $this->assertGreaterThan(0, count(self::all_calls()), 'D5: the plugin source has translatable strings to check.');
    }

    private function assert_file_rules(string $file): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/' . $file);
        $this->assertStringNotContainsString('load_plugin_textdomain', $src, "D5: {$file} must not call load_plugin_textdomain (WordPress loads translations since 4.6).");
        if ($file === 'hoolaha.php') {
            $this->assertMatchesRegularExpression('/^\s*\*?\s*Text Domain:\s*hoolaha\s*$/m', $src, 'D5: hoolaha.php keeps the Text Domain header.');
            $this->assertMatchesRegularExpression('/^\s*\*?\s*Domain Path:\s*\/languages\s*$/m', $src, 'D5: hoolaha.php keeps the Domain Path header.');
        }
    }

    /** @return list<string> paths relative to the plugin root */
    private static function files(): array
    {
        if (self::$files === null) {
            $root = dirname(__DIR__);
            $found = ['hoolaha.php', 'uninstall.php'];
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->getExtension() === 'php') {
                    $found[] = substr($f->getPathname(), strlen($root) + 1);
                }
            }
            sort($found);
            self::$files = $found;
        }
        return self::$files;
    }

    /** @return list<array<string, mixed>> */
    private static function all_calls(): array
    {
        return array_merge(...array_map([self::class, 'calls_in'], self::files()));
    }

    /** @return list<array<string, mixed>> */
    private static function calls_in(string $file): array
    {
        if (isset(self::$calls[$file])) {
            return self::$calls[$file];
        }
        $tokens = token_get_all((string) file_get_contents(dirname(__DIR__) . '/' . $file));
        $calls = [];
        foreach ($tokens as $i => $t) {
            if (! is_array($t) || $t[0] !== T_STRING || ! isset(self::FUNCTIONS[$t[1]])) {
                continue;
            }
            $prev = self::neighbour($tokens, $i, -1);
            if ($prev !== null && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $open = self::neighbour($tokens, $i, 1, true);
            if ($open !== '(') {
                continue;
            }
            $calls[] = self::describe($file, $tokens, $i);
        }
        return self::$calls[$file] = $calls;
    }

    /** @param list<array|string> $tokens @return array<string, mixed> */
    private static function describe(string $file, array $tokens, int $at): array
    {
        $fn = $tokens[$at][1];
        [$domain_at, $context_at, $plural] = self::FUNCTIONS[$fn];
        $args = [[]];
        $depth = 0;
        for ($j = $at + 2; $j < count($tokens); $j++) {
            $t = $tokens[$j];
            $s = is_array($t) ? $t[1] : $t;
            if (in_array($s, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($s, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($s === ',' && $depth === 0) {
                $args[] = [];
                continue;
            }
            if (! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT], true)) {
                $args[count($args) - 1][] = $t;
            }
        }
        $literal = static function (?array $arg): ?string {
            if ($arg === null || count($arg) !== 1 || ! is_array($arg[0]) || $arg[0][0] !== T_CONSTANT_ENCAPSED_STRING) {
                return null;
            }
            $raw = $arg[0][1];
            return $raw[0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], substr($raw, 1, -1)) : stripcslashes(substr($raw, 1, -1));
        };
        $line = $tokens[$at][2];
        $translators = false;
        for ($k = $at - 1; $k >= 0 && $k > $at - 60; $k--) {
            if (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $translators = stripos($tokens[$k][1], 'translators:') !== false && $line - ($tokens[$k][2] + substr_count($tokens[$k][1], "\n")) <= 2;
                break;
            }
        }
        $domain = $literal($args[$domain_at] ?? null);
        return [
            'file' => $file,
            'line' => $line,
            'fn' => $fn,
            'text' => $literal($args[0] ?? null),
            'plural' => $plural ? $literal($args[1] ?? null) : null,
            'context' => $context_at === null ? null : $literal($args[$context_at] ?? null),
            'domain' => $domain,
            'domain_literal' => $domain !== null,
            'translators' => $translators,
        ];
    }

    /** @param list<array|string> $tokens */
    private static function neighbour(array $tokens, int $i, int $dir, bool $text = false): array|string|null
    {
        for ($j = $i + $dir; isset($tokens[$j]); $j += $dir) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $text && is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
        }
        return null;
    }

    /** @return array<string, true> keys: [context EOT] msgid [NUL plural] */
    private static function pot(): array
    {
        if (self::$pot !== null) {
            return self::$pot;
        }
        $pot = [];
        $cur = ['ctx' => null, 'id' => null, 'plural' => null];
        $field = null;
        $flush = static function () use (&$cur, &$pot): void {
            if ($cur['id'] !== null && $cur['id'] !== '') {
                $key = ($cur['ctx'] === null ? '' : $cur['ctx'] . "\x04") . $cur['id'];
                $pot[$key] = true;
                if ($cur['plural'] !== null) {
                    $pot[$key . "\x00" . $cur['plural']] = true;
                }
            }
            $cur = ['ctx' => null, 'id' => null, 'plural' => null];
        };
        foreach (file(dirname(__DIR__) . '/languages/hoolaha.pot', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?)\s+"(.*)"$/', $line, $m)) {
                $value = stripcslashes($m[2]);
                if ($m[1] === 'msgctxt') {
                    $flush();
                    $cur['ctx'] = $value;
                    $field = 'ctx';
                } elseif ($m[1] === 'msgid') {
                    if ($cur['id'] !== null) {
                        $flush();
                    }
                    $cur['id'] = $value;
                    $field = 'id';
                } elseif ($m[1] === 'msgid_plural') {
                    $cur['plural'] = $value;
                    $field = 'plural';
                } else {
                    $field = null;
                }
            } elseif (preg_match('/^"(.*)"$/', $line, $m) && $field !== null) {
                $cur[$field] .= stripcslashes($m[1]);
            } elseif (trim($line) === '') {
                $flush();
                $field = null;
            }
        }
        $flush();
        return self::$pot = $pot;
    }

    protected function runs(): int
    {
        return 60;
    }

    protected function maxActions(): int
    {
        return 12;
    }
}
