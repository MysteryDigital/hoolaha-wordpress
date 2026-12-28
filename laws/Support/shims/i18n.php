<?php
/**
 * WordPress function shims: i18n
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

if (! function_exists('_e')) {
    function _e($text, $domain = 'default')
    {
        echo $text;
    }
}

if (! function_exists('_x')) {
    function _x($text, $context, $domain = 'default')
    {
        return $text;
    }
}

if (! function_exists('esc_html__')) {
    function esc_html__($text, $domain = 'default')
    {
        return Laws\Support\Wp_Text::esc_html($text);
    }
}

if (! function_exists('esc_html_e')) {
    function esc_html_e($text, $domain = 'default')
    {
        echo Laws\Support\Wp_Text::esc_html($text);
    }
}

if (! function_exists('esc_html_x')) {
    function esc_html_x($text, $context, $domain = 'default')
    {
        return Laws\Support\Wp_Text::esc_html($text);
    }
}

if (! function_exists('esc_attr__')) {
    function esc_attr__($text, $domain = 'default')
    {
        return Laws\Support\Wp_Text::esc_html($text);
    }
}

if (! function_exists('esc_attr_e')) {
    function esc_attr_e($text, $domain = 'default')
    {
        echo Laws\Support\Wp_Text::esc_html($text);
    }
}

if (! function_exists('_n')) {
    function _n($single, $plural, $number, $domain = 'default')
    {
        return 1 === (int) $number ? $single : $plural;
    }
}

if (! function_exists('_nx')) {
    function _nx($single, $plural, $number, $context, $domain = 'default')
    {
        return 1 === (int) $number ? $single : $plural;
    }
}

if (! function_exists('number_format_i18n')) {
    function number_format_i18n($number, $decimals = 0)
    {
        return number_format((float) $number, (int) $decimals);
    }
}

if (! function_exists('get_locale')) {
    function get_locale()
    {
        return 'en_US';
    }
}

if (! function_exists('load_plugin_textdomain')) {
    function load_plugin_textdomain($domain, $deprecated = false, $plugin_rel_path = false)
    {
        return true;
    }
}
