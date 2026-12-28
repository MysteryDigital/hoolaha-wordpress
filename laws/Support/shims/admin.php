<?php
/**
 * WordPress function shims: admin
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('admin_url')) {
    function admin_url($path = '', $scheme = 'admin')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->admin_url((string) $path);
    }
}

if (! function_exists('home_url')) {
    function home_url($path = '', $scheme = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->home_url((string) $path);
    }
}

if (! function_exists('site_url')) {
    function site_url($path = '', $scheme = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->site_url((string) $path);
    }
}

if (! function_exists('get_bloginfo')) {
    function get_bloginfo($show = '', $filter = 'raw')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_bloginfo((string) $show);
    }
}

if (! function_exists('is_admin')) {
    function is_admin()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->is_admin;
    }
}

if (! function_exists('is_network_admin')) {
    function is_network_admin()
    {
        return false;
    }
}

if (! function_exists('is_ssl')) {
    function is_ssl()
    {
        return true;
    }
}

if (! function_exists('wp_doing_ajax')) {
    function wp_doing_ajax()
    {
        return false;
    }
}

if (! function_exists('wp_safe_redirect')) {
    function wp_safe_redirect($location, $status = 302, $x_redirect_by = 'WordPress')
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->wp_safe_redirect((string) $location, (int) $status);
    }
}

if (! function_exists('wp_redirect')) {
    function wp_redirect($location, $status = 302, $x_redirect_by = 'WordPress')
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->wp_redirect((string) $location, (int) $status);
    }
}

if (! function_exists('wp_validate_redirect')) {
    function wp_validate_redirect($location, $fallback_url = '')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_validate_redirect((string) $location, (string) $fallback_url);
    }
}

if (! function_exists('wp_get_referer')) {
    function wp_get_referer()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_get_referer();
    }
}

if (! function_exists('add_options_page')) {
    function add_options_page($page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->add_options_page($page_title, $menu_title, $capability, $menu_slug, $callback);
    }
}

if (! function_exists('add_posts_page')) {
    function add_posts_page($page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->add_posts_page($page_title, $menu_title, $capability, $menu_slug, $callback);
    }
}

if (! function_exists('add_menu_page')) {
    function add_menu_page($page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon_url = '', $position = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->add_menu_page($page_title, $menu_title, $capability, $menu_slug, $callback);
    }
}

if (! function_exists('add_submenu_page')) {
    function add_submenu_page($parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->add_submenu_page($parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback);
    }
}

if (! function_exists('get_current_screen')) {
    function get_current_screen()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_current_screen();
    }
}

if (! function_exists('get_admin_page_title')) {
    function get_admin_page_title()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_admin_page_title();
    }
}

if (! function_exists('add_meta_box')) {
    function add_meta_box($id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default', $callback_args = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->add_meta_box($id, $title, $callback, $screen, $context, $priority, $callback_args);
    }
}

if (! function_exists('register_activation_hook')) {
    function register_activation_hook($file, $callback)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->register_activation_hook($file, $callback);
    }
}

if (! function_exists('register_deactivation_hook')) {
    function register_deactivation_hook($file, $callback)
    {
    }
}

if (! function_exists('register_uninstall_hook')) {
    function register_uninstall_hook($file, $callback)
    {
    }
}

if (! function_exists('wp_add_privacy_policy_content')) {
    function wp_add_privacy_policy_content($plugin_name, $policy_text)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->wp_add_privacy_policy_content($plugin_name, $policy_text);
    }
}

if (! function_exists('wp_dropdown_users')) {
    function wp_dropdown_users($args = '')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_dropdown_users(is_array($args) ? $args : array());
    }
}

if (! function_exists('wp_dropdown_categories')) {
    function wp_dropdown_categories($args = '')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_dropdown_categories(is_array($args) ? $args : array());
    }
}

if (! function_exists('current_time')) {
    function current_time($type, $gmt = 0)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->current_time($type, (bool) $gmt);
    }
}

if (! function_exists('wp_date')) {
    function wp_date($format, $timestamp = null, $timezone = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_date($format, $timestamp);
    }
}

if (! function_exists('_doing_it_wrong')) {
    function _doing_it_wrong($function_name, $message, $version)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->doing_it_wrong($function_name, $message);
    }
}

if (! function_exists('_deprecated_function')) {
    function _deprecated_function($function_name, $version, $replacement = '')
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->notices[] = '_deprecated_function: ' . $function_name;
    }
}
