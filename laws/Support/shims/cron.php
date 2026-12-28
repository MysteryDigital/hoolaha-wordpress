<?php
/**
 * WordPress function shims: cron
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = array(), $wp_error = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_schedule_single_event((int) $timestamp, $hook, $args, (bool) $wp_error);
    }
}

if (! function_exists('wp_schedule_event')) {
    function wp_schedule_event($timestamp, $recurrence, $hook, $args = array(), $wp_error = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_schedule_event((int) $timestamp, $recurrence, $hook, $args, (bool) $wp_error);
    }
}

if (! function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_next_scheduled($hook, $args);
    }
}

if (! function_exists('wp_unschedule_event')) {
    function wp_unschedule_event($timestamp, $hook, $args = array(), $wp_error = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_unschedule_event((int) $timestamp, $hook, $args);
    }
}

if (! function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook($hook, $args = array(), $wp_error = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_clear_scheduled_hook($hook, $args);
    }
}

if (! function_exists('wp_unschedule_hook')) {
    function wp_unschedule_hook($hook, $wp_error = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_unschedule_hook($hook);
    }
}

if (! function_exists('wp_get_scheduled_event')) {
    function wp_get_scheduled_event($hook, $args = array(), $timestamp = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_get_scheduled_event($hook, $args, $timestamp);
    }
}

if (! function_exists('wp_doing_cron')) {
    function wp_doing_cron()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->context === 'cron';
    }
}
