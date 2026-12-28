<?php
/**
 * WordPress function shims: options
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('get_option')) {
    function get_option($option, $default = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_option($option, $default, func_num_args() > 1);
    }
}

if (! function_exists('add_option')) {
    function add_option($option, $value = '', $deprecated = '', $autoload = 'yes')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->add_option($option, $value, $deprecated, $autoload);
    }
}

if (! function_exists('update_option')) {
    function update_option($option, $value, $autoload = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->update_option($option, $value, $autoload);
    }
}

if (! function_exists('delete_option')) {
    function delete_option($option)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->delete_option($option);
    }
}

if (! function_exists('sanitize_option')) {
    function sanitize_option($option, $value)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->sanitize_option($option, $value);
    }
}

if (! function_exists('get_site_option')) {
    function get_site_option($option, $default = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_site_option($option, $default);
    }
}

if (! function_exists('update_site_option')) {
    function update_site_option($option, $value)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->update_site_option($option, $value);
    }
}

if (! function_exists('get_transient')) {
    function get_transient($transient)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_transient($transient);
    }
}

if (! function_exists('set_transient')) {
    function set_transient($transient, $value, $expiration = 0)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->set_transient($transient, $value, (int) $expiration);
    }
}

if (! function_exists('delete_transient')) {
    function delete_transient($transient)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->delete_transient($transient);
    }
}

if (! function_exists('register_setting')) {
    function register_setting($option_group, $option_name, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->register_setting($option_group, $option_name, is_array($args) ? $args : array());
    }
}

if (! function_exists('add_settings_section')) {
    function add_settings_section($id, $title, $callback, $page)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->add_settings_section($id, $title, $callback, $page);
    }
}

if (! function_exists('add_settings_field')) {
    function add_settings_field($id, $title, $callback, $page, $section = 'default', $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->add_settings_field($id, $title, $callback, $page, $section, $args);
    }
}

if (! function_exists('do_settings_sections')) {
    function do_settings_sections($page)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->do_settings_sections($page);
    }
}

if (! function_exists('do_settings_fields')) {
    function do_settings_fields($page, $section)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->do_settings_fields($page, $section);
    }
}

if (! function_exists('settings_fields')) {
    function settings_fields($option_group)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->settings_fields($option_group);
    }
}

if (! function_exists('add_settings_error')) {
    function add_settings_error($setting, $code, $message, $type = 'error')
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->add_settings_error($setting, $code, $message, $type);
    }
}

if (! function_exists('get_settings_errors')) {
    function get_settings_errors($setting = '', $sanitize = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_settings_errors($setting, $sanitize);
    }
}

if (! function_exists('settings_errors')) {
    function settings_errors($setting = '', $sanitize = false, $hide_on_update = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->settings_errors($setting, $sanitize);
    }
}

if (! function_exists('submit_button')) {
    function submit_button($text = null, $type = 'primary', $name = 'submit', $wrap = true, $other_attributes = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->submit_button($text, $type, $name, $wrap, $other_attributes);
    }
}

if (! function_exists('checked')) {
    function checked($checked, $current = true, $display = true)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->checked_selected($checked, $current, $display, 'checked');
    }
}

if (! function_exists('selected')) {
    function selected($selected, $current = true, $display = true)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->checked_selected($selected, $current, $display, 'selected');
    }
}

if (! function_exists('disabled')) {
    function disabled($disabled, $current = true, $display = true)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->checked_selected($disabled, $current, $display, 'disabled');
    }
}

if (! function_exists('__return_false')) {
    function __return_false()
    {
        return false;
    }
}

if (! function_exists('__return_true')) {
    function __return_true()
    {
        return true;
    }
}

if (! function_exists('__return_empty_string')) {
    function __return_empty_string()
    {
        return '';
    }
}

if (! function_exists('__return_null')) {
    function __return_null()
    {
        return null;
    }
}

if (! function_exists('__return_empty_array')) {
    function __return_empty_array()
    {
        return array();
    }
}

if (! function_exists('__return_zero')) {
    function __return_zero()
    {
        return 0;
    }
}
