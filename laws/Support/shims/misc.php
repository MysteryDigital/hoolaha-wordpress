<?php
/**
 * Small WordPress helpers that no fake needs state for.
 */

declare(strict_types=1);

if (! function_exists('wp_cache_get')) {
    function wp_cache_get($key, $group = '', $force = false, &$found = null)
    {
        $found = false;
        return false;
    }
}

if (! function_exists('wp_cache_set')) {
    function wp_cache_set($key, $data, $group = '', $expire = 0)
    {
        return true;
    }
}

if (! function_exists('wp_cache_delete')) {
    function wp_cache_delete($key, $group = '')
    {
        return true;
    }
}

if (! function_exists('wp_get_environment_type')) {
    function wp_get_environment_type()
    {
        return 'production';
    }
}

if (! function_exists('wp_is_json_request')) {
    function wp_is_json_request()
    {
        return false;
    }
}

if (! function_exists('wp_list_pluck')) {
    function wp_list_pluck($input_list, $field, $index_key = null)
    {
        return array_column(array_map(static fn ($i) => (array) $i, (array) $input_list), $field, $index_key);
    }
}

if (! function_exists('size_format')) {
    function size_format($bytes, $decimals = 0)
    {
        return number_format((float) $bytes / 1048576, (int) $decimals) . ' MB';
    }
}

if (! function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}
