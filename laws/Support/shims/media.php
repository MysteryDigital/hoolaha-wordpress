<?php
/**
 * WordPress function shims: media
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('download_url')) {
    function download_url($url, $timeout = 300, $signature_verification = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->download_url((string) $url, (int) $timeout);
    }
}

if (! function_exists('media_handle_sideload')) {
    function media_handle_sideload($file_array, $post_id = 0, $desc = null, $post_data = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->media_handle_sideload($file_array, (int) $post_id, $desc);
    }
}

if (! function_exists('wp_get_image_mime')) {
    function wp_get_image_mime($file)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_get_image_mime((string) $file);
    }
}

if (! function_exists('wp_delete_file')) {
    function wp_delete_file($file)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->wp_delete_file((string) $file);
    }
}

if (! function_exists('wp_tempnam')) {
    function wp_tempnam($filename = '', $dir = '')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_tempnam((string) $filename);
    }
}

if (! function_exists('wp_get_attachment_url')) {
    function wp_get_attachment_url($attachment_id = 0)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_get_attachment_url((int) $attachment_id);
    }
}
