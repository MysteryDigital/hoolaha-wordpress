<?php
/**
 * WordPress function shims: posts
 *
 * Generated once from a table, then maintained by hand. Every function delegates to Fake_Wp::current().
 * Guarded so a law-specific shim file (zz-*.php) can define a function first.
 */

declare(strict_types=1);

if (! function_exists('get_post')) {
    function get_post($post = null, $output = 'OBJECT', $filter = 'raw')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_post($post);
    }
}

if (! function_exists('get_posts')) {
    function get_posts($args = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_posts(is_array($args) ? $args : array());
    }
}

if (! function_exists('wp_insert_post')) {
    function wp_insert_post($postarr, $wp_error = false, $fire_after_hooks = true)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_insert_post($postarr, (bool) $wp_error, (bool) $fire_after_hooks);
    }
}

if (! function_exists('wp_update_post')) {
    function wp_update_post($postarr = array(), $wp_error = false, $fire_after_hooks = true)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_update_post($postarr, (bool) $wp_error, (bool) $fire_after_hooks);
    }
}

if (! function_exists('wp_delete_post')) {
    function wp_delete_post($postid = 0, $force_delete = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_delete_post((int) $postid, (bool) $force_delete);
    }
}

if (! function_exists('wp_trash_post')) {
    function wp_trash_post($post_id = 0)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_trash_post((int) $post_id);
    }
}

if (! function_exists('wp_untrash_post')) {
    function wp_untrash_post($post_id = 0)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_untrash_post((int) $post_id);
    }
}

if (! function_exists('wp_publish_post')) {
    function wp_publish_post($post)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->wp_publish_post($post);
    }
}

if (! function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_post_meta((int) $post_id, (string) $key, (bool) $single);
    }
}

if (! function_exists('add_post_meta')) {
    function add_post_meta($post_id, $meta_key, $meta_value, $unique = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->add_post_meta((int) $post_id, $meta_key, $meta_value, (bool) $unique);
    }
}

if (! function_exists('update_post_meta')) {
    function update_post_meta($post_id, $meta_key, $meta_value, $prev_value = '')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->update_post_meta((int) $post_id, $meta_key, $meta_value, $prev_value);
    }
}

if (! function_exists('delete_post_meta')) {
    function delete_post_meta($post_id, $meta_key, $meta_value = '')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->delete_post_meta((int) $post_id, $meta_key, $meta_value);
    }
}

if (! function_exists('delete_post_meta_by_key')) {
    function delete_post_meta_by_key($post_meta_key)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->delete_post_meta_by_key($post_meta_key);
    }
}

if (! function_exists('metadata_exists')) {
    function metadata_exists($meta_type, $object_id, $meta_key)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->metadata_exists($meta_type, (int) $object_id, $meta_key);
    }
}

if (! function_exists('get_post_status')) {
    function get_post_status($post = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_post_status($post);
    }
}

if (! function_exists('get_post_type')) {
    function get_post_type($post = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_post_type($post);
    }
}

if (! function_exists('get_post_field')) {
    function get_post_field($field, $post = null, $context = 'display')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_post_field($field, $post, $context);
    }
}

if (! function_exists('get_the_title')) {
    function get_the_title($post = 0)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_the_title($post);
    }
}

if (! function_exists('get_the_excerpt')) {
    function get_the_excerpt($post = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_the_excerpt($post);
    }
}

if (! function_exists('get_permalink')) {
    function get_permalink($post = 0, $leavename = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_permalink($post);
    }
}

if (! function_exists('get_edit_post_link')) {
    function get_edit_post_link($post = 0, $context = 'display')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_edit_post_link($post, $context);
    }
}

if (! function_exists('get_post_types')) {
    function get_post_types($args = array(), $output = 'names', $operator = 'and')
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_post_types($args, $output, $operator);
    }
}

if (! function_exists('get_post_type_object')) {
    function get_post_type_object($post_type)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_post_type_object((string) $post_type);
    }
}

if (! function_exists('post_type_exists')) {
    function post_type_exists($post_type)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->post_type_exists((string) $post_type);
    }
}

if (! function_exists('post_type_supports')) {
    function post_type_supports($post_type, $feature)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->post_type_supports($post_type, $feature);
    }
}

if (! function_exists('register_post_type')) {
    function register_post_type($post_type, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->register_post_type($post_type, $args);
    }
}

if (! function_exists('wp_is_post_revision')) {
    function wp_is_post_revision($post)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_is_post_revision($post);
    }
}

if (! function_exists('wp_is_post_autosave')) {
    function wp_is_post_autosave($post)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_is_post_autosave($post);
    }
}

if (! function_exists('post_password_required')) {
    function post_password_required($post = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->post_password_required($post);
    }
}

if (! function_exists('set_post_thumbnail')) {
    function set_post_thumbnail($post, $thumbnail_id)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->set_post_thumbnail($post, (int) $thumbnail_id);
    }
}

if (! function_exists('get_post_thumbnail_id')) {
    function get_post_thumbnail_id($post = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->get_post_thumbnail_id($post);
    }
}

if (! function_exists('has_post_thumbnail')) {
    function has_post_thumbnail($post = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return (bool) $w->get_post_thumbnail_id($post);
    }
}

if (! function_exists('term_exists')) {
    function term_exists($term, $taxonomy = '', $parent = null)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->term_exists($term, (string) $taxonomy);
    }
}

if (! function_exists('wp_set_post_terms')) {
    function wp_set_post_terms($post_id = 0, $terms = array(), $taxonomy = 'post_tag', $append = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->set_object_terms((int) $post_id, is_array($terms) ? $terms : explode(',', (string) $terms), $taxonomy); return $w->post_term_ids((int) $post_id, $taxonomy);
    }
}

if (! function_exists('wp_set_post_categories')) {
    function wp_set_post_categories($post_id = 0, $post_categories = array(), $append = false)
    {
        $w = Laws\Support\Fake_Wp::current();
        $w->set_object_terms((int) $post_id, (array) $post_categories, 'category'); return $w->post_term_ids((int) $post_id, 'category');
    }
}

if (! function_exists('wp_get_post_categories')) {
    function wp_get_post_categories($post_id = 0, $args = array())
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->post_term_ids((int) $post_id, 'category');
    }
}

if (! function_exists('wp_save_post_revision')) {
    function wp_save_post_revision($post_id)
    {
        $w = Laws\Support\Fake_Wp::current();
        return $w->wp_save_post_revision((int) $post_id);
    }
}
