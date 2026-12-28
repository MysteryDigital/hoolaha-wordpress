<?php
/**
 * WordPress function shims the share settings and meta box need.
 *
 * Time zones are not modelled (README, fidelity limits): the site is UTC.
 */

declare(strict_types=1);

if (! function_exists('wp_timezone')) {
    function wp_timezone()
    {
        return new DateTimeZone('UTC');
    }
}

if (! function_exists('get_categories')) {
    function get_categories($args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return array_map(static fn (array $t): object => (object) $t, array_values($w->blog->terms['category'] ?? []));
    }
}

if (! function_exists('is_object_in_taxonomy')) {
    function is_object_in_taxonomy($object_type, $taxonomy)
    {
        // Only posts have categories in the fake WordPress.
        return $object_type === 'post' && $taxonomy === 'category';
    }
}
