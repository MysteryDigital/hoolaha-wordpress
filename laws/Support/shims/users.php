<?php
/**
 * WordPress function shims: users
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('current_user_can')) {
    function current_user_can($capability, ...$args)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->current_user_can($capability, ...$args);
    }
}

if (! function_exists('user_can')) {
    function user_can($user, $capability, ...$args)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->user_can(is_object($user) ? (int) $user->ID : (int) $user, $capability, ...$args);
    }
}

if (! function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_current_user_id();
    }
}

if (! function_exists('wp_get_current_user')) {
    function wp_get_current_user()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_get_current_user();
    }
}

if (! function_exists('wp_set_current_user')) {
    function wp_set_current_user($id, $name = '')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_set_current_user((int) $id);
    }
}

if (! function_exists('is_user_logged_in')) {
    function is_user_logged_in()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->is_user_logged_in();
    }
}

if (! function_exists('get_userdata')) {
    function get_userdata($user_id)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_userdata($user_id);
    }
}

if (! function_exists('get_user_by')) {
    function get_user_by($field, $value)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_user_by($field, $value);
    }
}

if (! function_exists('get_users')) {
    function get_users($args = [])
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_users((array) $args);
    }
}

if (! function_exists('is_super_admin')) {
    function is_super_admin($user_id = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->is_super_admin($user_id === false ? null : (int) $user_id);
    }
}

if (! function_exists('wp_create_nonce')) {
    function wp_create_nonce($action = -1)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_create_nonce($action);
    }
}

if (! function_exists('wp_verify_nonce')) {
    function wp_verify_nonce($nonce, $action = -1)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_verify_nonce($nonce, $action);
    }
}

if (! function_exists('wp_nonce_field')) {
    function wp_nonce_field($action = -1, $name = '_wpnonce', $referer = true, $display = true)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_nonce_field($action, $name, (bool) $referer, (bool) $display);
    }
}

if (! function_exists('wp_nonce_url')) {
    function wp_nonce_url($actionurl, $action = -1, $name = '_wpnonce')
    {
        $w = Laws\Support\Fake_Wp::current();
        return str_replace('&amp;', '&', Laws\Support\Wp_Text::add_query_arg($name, $w->wp_create_nonce($action), $actionurl));
    }
}

if (! function_exists('check_admin_referer')) {
    function check_admin_referer($action = -1, $query_arg = '_wpnonce')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->check_admin_referer($action, $query_arg);
    }
}

if (! function_exists('wp_die')) {
    function wp_die($message = '', $title = '', $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->wp_die($message, $title, $args);
    }
}
