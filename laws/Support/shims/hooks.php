<?php
/**
 * WordPress function shims: hooks
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('add_filter')) {
    function add_filter($hook_name, $callback, $priority = 10, $accepted_args = 1)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->add($hook_name, $callback, (int) $priority, (int) $accepted_args);
    }
}

if (! function_exists('add_action')) {
    function add_action($hook_name, $callback, $priority = 10, $accepted_args = 1)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->add($hook_name, $callback, (int) $priority, (int) $accepted_args);
    }
}

if (! function_exists('remove_filter')) {
    function remove_filter($hook_name, $callback, $priority = 10)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->remove($hook_name, $callback, (int) $priority);
    }
}

if (! function_exists('remove_action')) {
    function remove_action($hook_name, $callback, $priority = 10)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->remove($hook_name, $callback, (int) $priority);
    }
}

if (! function_exists('remove_all_filters')) {
    function remove_all_filters($hook_name, $priority = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->remove_all($hook_name, $priority);
    }
}

if (! function_exists('remove_all_actions')) {
    function remove_all_actions($hook_name, $priority = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->remove_all($hook_name, $priority);
    }
}

if (! function_exists('has_filter')) {
    function has_filter($hook_name, $callback = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->has($hook_name, $callback);
    }
}

if (! function_exists('has_action')) {
    function has_action($hook_name, $callback = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->has($hook_name, $callback);
    }
}

if (! function_exists('do_action')) {
    function do_action($hook_name, ...$arg)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->hooks->run_action($hook_name, $arg);
    }
}

if (! function_exists('do_action_ref_array')) {
    function do_action_ref_array($hook_name, $args)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->hooks->run_action($hook_name, array_values($args));
    }
}

if (! function_exists('apply_filters')) {
    function apply_filters($hook_name, $value, ...$args)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->apply($hook_name, $value, $args);
    }
}

if (! function_exists('apply_filters_ref_array')) {
    function apply_filters_ref_array($hook_name, $args)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->apply($hook_name, $args[0] ?? null, array_slice(array_values($args), 1));
    }
}

if (! function_exists('did_action')) {
    function did_action($hook_name)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->did_action($hook_name);
    }
}

if (! function_exists('did_filter')) {
    function did_filter($hook_name)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->did_filter($hook_name);
    }
}

if (! function_exists('current_filter')) {
    function current_filter()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->current();
    }
}

if (! function_exists('current_action')) {
    function current_action()
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->current();
    }
}

if (! function_exists('doing_action')) {
    function doing_action($hook_name = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->doing($hook_name);
    }
}

if (! function_exists('doing_filter')) {
    function doing_filter($hook_name = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->hooks->doing($hook_name);
    }
}
