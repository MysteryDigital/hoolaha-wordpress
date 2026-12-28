<?php
/**
 * WordPress function shims the diagnostics need.
 *
 * Time zones are not modelled (README, fidelity limits): the site is UTC.
 */

declare(strict_types=1);

if (! function_exists('_get_cron_array')) {
    function _get_cron_array()
    {
        return Laws\Support\Fake_Wp::current()->blog->cron;
    }
}

if (! function_exists('wp_timezone_string')) {
    function wp_timezone_string()
    {
        return 'UTC';
    }
}
