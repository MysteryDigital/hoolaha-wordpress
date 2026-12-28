<?php
/**
 * WordPress function shims: http
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('wp_remote_request')) {
    function wp_remote_request($url, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->http()->request($url, $args);
    }
}

if (! function_exists('wp_remote_get')) {
    function wp_remote_get($url, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->http()->request($url, array('method' => 'GET') + $args);
    }
}

if (! function_exists('wp_remote_post')) {
    function wp_remote_post($url, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->http()->request($url, array('method' => 'POST') + $args);
    }
}

if (! function_exists('wp_remote_head')) {
    function wp_remote_head($url, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->http()->request($url, array('method' => 'HEAD') + $args);
    }
}

if (! function_exists('wp_safe_remote_request')) {
    function wp_safe_remote_request($url, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->http()->request($url, array('reject_unsafe_urls' => true) + $args);
    }
}

if (! function_exists('wp_safe_remote_get')) {
    function wp_safe_remote_get($url, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->http()->request($url, array('method' => 'GET', 'reject_unsafe_urls' => true) + $args);
    }
}

if (! function_exists('wp_safe_remote_post')) {
    function wp_safe_remote_post($url, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->http()->request($url, array('method' => 'POST', 'reject_unsafe_urls' => true) + $args);
    }
}

if (! function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response)
    {
        return is_array($response) && isset($response['response']['code']) ? $response['response']['code'] : '';
    }
}

if (! function_exists('wp_remote_retrieve_response_message')) {
    function wp_remote_retrieve_response_message($response)
    {
        return is_array($response) && isset($response['response']['message']) ? $response['response']['message'] : '';
    }
}

if (! function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response)
    {
        return is_array($response) && isset($response['body']) ? $response['body'] : '';
    }
}

if (! function_exists('wp_remote_retrieve_headers')) {
    function wp_remote_retrieve_headers($response)
    {
        return is_array($response) && isset($response['headers']) ? $response['headers'] : array();
    }
}

if (! function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($response, $header)
    {
        return is_array($response) && isset($response['headers'][strtolower($header)]) ? $response['headers'][strtolower($header)] : '';
    }
}

if (! function_exists('wp_http_validate_url')) {
    function wp_http_validate_url($url)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->http()->validate_url((string) $url);
    }
}

if (! function_exists('wp_json_encode')) {
    function wp_json_encode($value, $flags = 0, $depth = 512)
    {
        return json_encode($value, $flags, $depth);
    }
}

if (! function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_parse_url((string) $url, (int) $component);
    }
}
