<?php

declare(strict_types=1);

namespace Laws\Support;

/**
 * Just enough of $wpdb for uninstall.php: DELETE FROM options WHERE option_name LIKE '..' [OR ...]
 * on the current site. Anything else is a harness gap, so it fails loudly.
 */
final class Fake_Wpdb
{
    public string $options = 'wp_options';

    public function query(string $sql): int|bool
    {
        if (! preg_match('/^DELETE FROM \S+ WHERE (option_name LIKE \'(?:[^\'\\\\]|\\\\.)*\'(?: OR option_name LIKE \'(?:[^\'\\\\]|\\\\.)*\')*)$/', trim($sql), $m)) {
            throw new \LogicException("Fake_Wpdb does not understand: {$sql}");
        }
        preg_match_all('/LIKE \'((?:[^\'\\\\]|\\\\.)*)\'/', $m[1], $likes);
        $regexes = array_map(static function (string $like): string {
            $re = '';
            for ($i = 0, $n = strlen($like); $i < $n; $i++) {
                $c = $like[$i];
                if ($c === '\\' && $i + 1 < $n) {
                    $re .= preg_quote($like[++$i], '/');
                } elseif ($c === '%') {
                    $re .= '.*';
                } elseif ($c === '_') {
                    $re .= '.';
                } else {
                    $re .= preg_quote($c, '/');
                }
            }
            return '/^' . $re . '$/s';
        }, $likes[1]);

        $blog = Fake_Wp::current()->blog;
        $deleted = 0;
        foreach (array_keys($blog->options) as $name) {
            foreach ($regexes as $re) {
                if (preg_match($re, (string) $name)) {
                    unset($blog->options[$name]);
                    $deleted++;
                    break;
                }
            }
        }
        return $deleted;
    }
}
