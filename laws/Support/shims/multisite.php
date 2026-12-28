<?php
/**
 * WordPress function shims: multisite
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('is_multisite')) {
    function is_multisite()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->multisite;
    }
}

if (! function_exists('get_current_blog_id')) {
    function get_current_blog_id()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_current_blog_id();
    }
}

if (! function_exists('switch_to_blog')) {
    function switch_to_blog($new_blog_id, $deprecated = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->switch_to_blog((int) $new_blog_id);
    }
}

if (! function_exists('restore_current_blog')) {
    function restore_current_blog()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->restore_current_blog();
    }
}

if (! function_exists('is_main_site')) {
    function is_main_site($site_id = null, $network_id = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return ($site_id ?? $w->get_current_blog_id()) === 1;
    }
}

if (! function_exists('get_sites')) {
    function get_sites($args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        $out = array(); foreach ($w->blogs as $id => $b) { $out[] = (object) array('blog_id' => (string) $id, 'siteurl' => $b->url); } return !empty($args['fields']) && 'ids' === $args['fields'] ? array_keys($w->blogs) : $out;
    }
}
