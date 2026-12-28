<?php
/**
 * Text helpers that copy WordPress behaviour: escaping, sanitising, slashing.
 *
 * Ported from the WordPress 6.4+ functions of the same names, trimmed to what the
 * plugin can reach. Where a port is looser than core it is noted in the method.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Wp_Text
{
    /** wp_check_invalid_utf8() without the strip option: invalid input becomes ''. */
    public static function check_utf8(string $text): string
    {
        return $text === '' || preg_match('//u', $text) === 1 ? $text : '';
    }

    /** esc_html() / esc_attr(): entities that are already valid stay as they are. */
    public static function esc_html(mixed $text): string
    {
        $text = is_scalar($text) || $text === null ? (string) $text : '';
        $safe = self::check_utf8($text);
        return $safe === '' ? '' : htmlspecialchars($safe, ENT_QUOTES, 'UTF-8', false);
    }

    /** esc_textarea(): encodes every ampersand. */
    public static function esc_textarea(mixed $text): string
    {
        return htmlspecialchars(is_scalar($text) || $text === null ? (string) $text : '', ENT_QUOTES, 'UTF-8');
    }

    /** @return list<string> */
    public static function allowed_protocols(): array
    {
        return ['http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn'];
    }

    /**
     * esc_url(). Limit: the IPv6 literal branch of core is not ported.
     *
     * @param list<string>|null $protocols
     */
    public static function esc_url(mixed $url, ?array $protocols = null, string $context = 'display'): string
    {
        $url = is_scalar($url) || $url === null ? (string) $url : '';
        if ($url === '') {
            return '';
        }
        $url = str_replace(' ', '%20', ltrim($url));
        $url = (string) preg_replace('|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $url);
        if ($url === '') {
            return '';
        }
        if (stripos($url, 'mailto:') !== 0) {
            $url = self::deep_replace(['%0d', '%0a', '%0D', '%0A'], $url);
        }
        $url = str_replace(';//', '://', $url);
        if (! str_contains($url, ':') && ! in_array($url[0], ['/', '#', '?'], true) && ! preg_match('/^[a-z0-9-]+?\.php/i', $url)) {
            $url = 'http://' . $url;
        }
        if ($context === 'display') {
            $url = Kses::normalize_entities($url);
            $url = str_replace('&amp;', '&#038;', $url);
            $url = str_replace("'", '&#039;', $url);
        }
        if ($url[0] === '/') {
            return $url;
        }
        $good = Kses::bad_protocol($url, $protocols ?? self::allowed_protocols());
        return strtolower($good) !== strtolower($url) ? '' : $url;
    }

    /** @param list<string> $search */
    private static function deep_replace(array $search, string $subject): string
    {
        $count = 1;
        while ($count) {
            $subject = str_replace($search, '', $subject, $count);
        }
        return $subject;
    }

    /** wp_strip_all_tags(). */
    public static function strip_all_tags(mixed $text, bool $remove_breaks = false): string
    {
        $text = is_scalar($text) || $text === null ? (string) $text : '';
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);
        $text = strip_tags($text);
        if ($remove_breaks) {
            $text = (string) preg_replace('/[\r\n\t ]+/', ' ', $text);
        }
        return trim($text);
    }

    /** sanitize_text_field() and sanitize_textarea_field() (core _sanitize_text_fields). */
    public static function sanitize_text(mixed $str, bool $keep_newlines = false): string
    {
        if (is_object($str) || is_array($str)) {
            return '';
        }
        $filtered = self::check_utf8((string) $str);
        if (str_contains($filtered, '<')) {
            $filtered = (string) preg_replace_callback(
                '%<[^>]*?((?=<)|>|$)%',
                static fn (array $m): string => str_contains($m[0], '>') ? $m[0] : self::esc_html($m[0]),
                $filtered
            );
            $filtered = self::strip_all_tags($filtered, false);
            $filtered = str_replace("<\n", "&lt;\n", $filtered);
        }
        if (! $keep_newlines) {
            $filtered = (string) preg_replace('/[\r\n\t ]+/', ' ', $filtered);
        }
        $filtered = trim($filtered);
        $found = false;
        while (preg_match('/%[a-f0-9]{2}/i', $filtered, $match)) {
            $filtered = str_replace($match[0], '', $filtered);
            $found = true;
        }
        if ($found) {
            $filtered = trim((string) preg_replace('/ +/', ' ', $filtered));
        }
        return $filtered;
    }

    /** sanitize_key(). */
    public static function sanitize_key(mixed $key): string
    {
        return is_scalar($key) ? (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)) : '';
    }

    /** sanitize_title() / sanitize_title_with_dashes(). Limit: no accent folding; non-ASCII letters are dropped. */
    public static function sanitize_title(string $title): string
    {
        $title = strtolower(strip_tags($title));
        $title = (string) preg_replace('/&.+?;/', '', $title);
        $title = str_replace('.', '-', $title);
        $title = (string) preg_replace('/[^%a-z0-9 _-]/', '', $title);
        $title = (string) preg_replace('/\s+/', '-', $title);
        $title = (string) preg_replace('|-+|', '-', $title);
        return trim($title, '-');
    }

    /** sanitize_file_name() (without the multi-extension upload check). */
    public static function sanitize_file_name(string $name): string
    {
        $special = ['?', '[', ']', '/', '\\', '=', '<', '>', ':', ';', ',', "'", '"', '&', '$', '#', '*', '(', ')', '|', '~', '`', '!', '{', '}', '%', '+', '’', '«', '»', '”', '“', chr(0)];
        $name = (string) preg_replace('#\x{00a0}#siu', ' ', $name);
        $name = str_replace($special, '', $name);
        $name = str_replace(['%20', '+'], '-', $name);
        $name = (string) preg_replace('/[\r\n\t -]+/', '-', $name);
        return trim($name, '.-_');
    }

    /** wp_unslash() / stripslashes_deep(). */
    public static function unslash(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::unslash(...), $value);
        }
        return is_string($value) ? stripslashes($value) : $value;
    }

    /** wp_slash(). */
    public static function slash(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::slash(...), $value);
        }
        return is_string($value) ? addslashes($value) : $value;
    }

    /** maybe_serialize(): arrays and objects are stored as a string. */
    public static function maybe_serialize(mixed $data): mixed
    {
        return is_array($data) || is_object($data) ? serialize($data) : $data;
    }

    /** What a database column does to a value: scalars become strings, arrays are serialised. */
    public static function to_db(mixed $value): string
    {
        $value = self::maybe_serialize($value);
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        return $value === null ? '' : (string) $value;
    }

    /** maybe_unserialize(): only values that look serialised are read back. */
    public static function from_db(string $value): mixed
    {
        if (strlen($value) > 3 && $value[1] === ':' && in_array($value[0], ['a', 'O', 's', 'i', 'd', 'b'], true)) {
            $data = @unserialize($value, ['allowed_classes' => false]);
            if ($data !== false || $value === 'b:0;') {
                return $data;
            }
        }
        return $value;
    }

    /** wp_is_uuid(), including core's quirk that `$` also matches before a final newline. */
    public static function is_uuid(mixed $uuid): bool
    {
        return is_string($uuid) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i', $uuid) === 1;
    }

    /** add_query_arg( $key, $value, $url ) and add_query_arg( array, $url ). A false value removes the key. */
    public static function add_query_arg(string|array $key, mixed $value, ?string $url): string
    {
        if (is_array($key)) {
            $args = $key;
            $url = is_string($value) ? $value : $url;
        } else {
            $args = [$key => $value];
        }
        $url ??= '';
        $fragment = '';
        if (($pos = strpos($url, '#')) !== false) {
            $fragment = substr($url, $pos);
            $url = substr($url, 0, $pos);
        }
        $query = '';
        if (($pos = strpos($url, '?')) !== false) {
            $query = substr($url, $pos + 1);
            $url = substr($url, 0, $pos);
        }
        parse_str($query, $existing);
        foreach ($args as $k => $v) {
            $existing[$k] = $v;
        }
        $existing = array_filter($existing, static fn ($v): bool => $v !== false && $v !== null);
        $built = http_build_query($existing, '', '&');
        return $url . ($built !== '' ? '?' . $built : '') . $fragment;
    }
}
