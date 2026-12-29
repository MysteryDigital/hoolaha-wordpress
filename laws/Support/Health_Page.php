<?php

declare(strict_types=1);

namespace Laws\Support;

/**
 * Reads Tools > Hoolaha activity back from its HTML, the way an owner sees it: health cards, log rows and the bug report text.
 */
final class Health_Page
{
    /**
     * @return list<array{title: string, level: string, code: string, cause: string, fix: string}>
     */
    public static function cards(string $html): array
    {
        preg_match_all('#<div class="hoolaha-finding[^"]*"><h3>(.*?)</h3><p><span class="hoolaha-pill[^"]*">(.*?)</span> [^<]*<code>(.*?)</code></p><p><strong>Why this happens</strong><br />(.*?)</p><p><strong>What to do</strong><br />(.*?)</p></div>#s', $html, $m, PREG_SET_ORDER);

        return array_map(static fn (array $c): array => [
            'title' => self::text($c[1]),
            'level' => self::text($c[2]),
            'code' => self::text($c[3]),
            'cause' => self::text($c[4]),
            'fix' => self::text($c[5]),
        ], $m);
    }

    /** The one status line a healthy site gets. */
    public static function says_healthy(string $html): bool
    {
        return str_contains($html, '<p role="status">Everything looks fine.');
    }

    /**
     * @return list<array{level: string, message: string, code: string}>
     */
    public static function rows(string $html): array
    {
        preg_match_all('#<tr><td>[^<]*</td><td><span class="hoolaha-pill[^"]*">(.*?)</span></td><td>(.*?)</td><td>(?:<code>(.*?)</code>)?</td></tr>#s', $html, $m, PREG_SET_ORDER);

        return array_map(static fn (array $r): array => ['level' => self::text($r[1]), 'message' => self::text($r[2]), 'code' => self::text($r[3] ?? '')], $m);
    }

    /** The text in the bug report box. */
    public static function report(string $html): string
    {
        preg_match('#<textarea id="hoolaha-bug-report"[^>]*>(.*?)</textarea>#s', $html, $m);

        return self::text($m[1] ?? '');
    }

    private static function text(string $escaped): string
    {
        return html_entity_decode($escaped, ENT_QUOTES, 'UTF-8');
    }
}
