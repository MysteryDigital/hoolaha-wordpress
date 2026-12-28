<?php
/**
 * WordPress function shims: escaping
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('esc_html')) {
    function esc_html($text)
    {
        return Laws\Support\Wp_Text::esc_html($text);
    }
}

if (! function_exists('esc_attr')) {
    function esc_attr($text)
    {
        return Laws\Support\Wp_Text::esc_html($text);
    }
}

if (! function_exists('esc_textarea')) {
    function esc_textarea($text)
    {
        return Laws\Support\Wp_Text::esc_textarea($text);
    }
}

if (! function_exists('esc_url')) {
    function esc_url($url, $protocols = null, $_context = 'display')
    {
        return Laws\Support\Wp_Text::esc_url($url, $protocols, $_context);
    }
}

if (! function_exists('esc_url_raw')) {
    function esc_url_raw($url, $protocols = null)
    {
        return Laws\Support\Wp_Text::esc_url($url, $protocols, 'db');
    }
}

if (! function_exists('sanitize_url')) {
    function sanitize_url($url, $protocols = null)
    {
        return Laws\Support\Wp_Text::esc_url($url, $protocols, 'db');
    }
}

if (! function_exists('esc_js')) {
    function esc_js($text)
    {
        return str_replace("\r", '', addcslashes((string) $text, "\\'\"\n"));
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field($str)
    {
        return Laws\Support\Wp_Text::sanitize_text($str, false);
    }
}

if (! function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field($str)
    {
        return Laws\Support\Wp_Text::sanitize_text($str, true);
    }
}

if (! function_exists('sanitize_key')) {
    function sanitize_key($key)
    {
        return Laws\Support\Wp_Text::sanitize_key($key);
    }
}

if (! function_exists('sanitize_title')) {
    function sanitize_title($title, $fallback_title = '', $context = 'save')
    {
        $t = Laws\Support\Wp_Text::sanitize_title((string) $title); return '' === $t ? $fallback_title : $t;
    }
}

if (! function_exists('sanitize_file_name')) {
    function sanitize_file_name($filename)
    {
        return Laws\Support\Wp_Text::sanitize_file_name((string) $filename);
    }
}

if (! function_exists('sanitize_email')) {
    function sanitize_email($email)
    {
        return (string) filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL) ?: '';
    }
}

if (! function_exists('is_email')) {
    function is_email($email, $deprecated = false)
    {
        return false !== filter_var((string) $email, FILTER_VALIDATE_EMAIL) ? $email : false;
    }
}

if (! function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return Laws\Support\Wp_Text::unslash($value);
    }
}

if (! function_exists('wp_slash')) {
    function wp_slash($value)
    {
        return Laws\Support\Wp_Text::slash($value);
    }
}

if (! function_exists('stripslashes_deep')) {
    function stripslashes_deep($value)
    {
        return Laws\Support\Wp_Text::unslash($value);
    }
}

if (! function_exists('absint')) {
    function absint($maybeint)
    {
        return abs((int) $maybeint);
    }
}

if (! function_exists('wp_kses_post')) {
    function wp_kses_post($data)
    {
        return Laws\Support\Kses::post((string) $data);
    }
}

if (! function_exists('wp_kses')) {
    function wp_kses($content, $allowed_html, $allowed_protocols = array())
    {
        return Laws\Support\Kses::post((string) $content);
    }
}

if (! function_exists('wp_kses_data')) {
    function wp_kses_data($data)
    {
        return Laws\Support\Kses::basic((string) $data);
    }
}

if (! function_exists('wp_filter_post_kses')) {
    function wp_filter_post_kses($data)
    {
        return Laws\Support\Wp_Text::slash(Laws\Support\Kses::post(Laws\Support\Wp_Text::unslash((string) $data)));
    }
}

if (! function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($text, $remove_breaks = false)
    {
        return Laws\Support\Wp_Text::strip_all_tags($text, (bool) $remove_breaks);
    }
}

if (! function_exists('wp_is_uuid')) {
    function wp_is_uuid($uuid, $version = null)
    {
        return Laws\Support\Wp_Text::is_uuid($uuid);
    }
}

if (! function_exists('add_query_arg')) {
    function add_query_arg(...$args)
    {
        if (is_array($args[0] ?? null)) { return Laws\Support\Wp_Text::add_query_arg($args[0], null, $args[1] ?? ''); } return Laws\Support\Wp_Text::add_query_arg((string) ($args[0] ?? ''), $args[1] ?? null, $args[2] ?? '');
    }
}

if (! function_exists('remove_query_arg')) {
    function remove_query_arg($key, $query = false)
    {
        $keys = (array) $key; $arr = array(); foreach ($keys as $k) { $arr[$k] = false; } return Laws\Support\Wp_Text::add_query_arg($arr, null, (string) $query);
    }
}

if (! function_exists('maybe_serialize')) {
    function maybe_serialize($data)
    {
        return Laws\Support\Wp_Text::maybe_serialize($data);
    }
}

if (! function_exists('maybe_unserialize')) {
    function maybe_unserialize($data)
    {
        return is_string($data) ? Laws\Support\Wp_Text::from_db($data) : $data;
    }
}

if (! function_exists('wp_parse_args')) {
    function wp_parse_args($args, $defaults = array())
    {
        return array_merge($defaults, (array) $args);
    }
}

if (! function_exists('trailingslashit')) {
    function trailingslashit($value)
    {
        return rtrim((string) $value, '/\\') . '/';
    }
}

if (! function_exists('untrailingslashit')) {
    function untrailingslashit($value)
    {
        return rtrim((string) $value, '/\\');
    }
}

if (! function_exists('wp_basename')) {
    function wp_basename($path, $suffix = '')
    {
        return basename((string) $path, $suffix);
    }
}

if (! function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4()
    {
        return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000, mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff));
    }
}

if (! function_exists('wp_hash')) {
    function wp_hash($data, $scheme = 'auth')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_hash((string) $data);
    }
}

if (! function_exists('wp_trim_words')) {
    function wp_trim_words($text, $num_words = 55, $more = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        $words = preg_split('/[\n\r\t ]+/', Laws\Support\Wp_Text::strip_all_tags($text), $num_words + 1, PREG_SPLIT_NO_EMPTY) ?: array(); return count($words) > $num_words ? implode(' ', array_slice($words, 0, $num_words)) . ($more ?? '&hellip;') : implode(' ', $words);
    }
}
