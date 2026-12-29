<?php
/**
 * Stylesheet functions. The laws do not render CSS, so these only accept the call.
 */

declare(strict_types=1);

if (! function_exists('wp_enqueue_style')) {
    function wp_enqueue_style($handle, $src = '', $deps = [], $ver = false, $media = 'all'): void
    {
    }
}

if (! function_exists('plugins_url')) {
    function plugins_url($path = '', $plugin = ''): string
    {
        return 'https://example.test/wp-content/plugins/hoolaha-wordpress/' . ltrim((string) $path, '/');
    }
}
