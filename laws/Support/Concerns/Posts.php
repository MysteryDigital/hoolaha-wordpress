<?php
/**
 * Posts, post meta, terms, revisions and post queries of the fake WordPress.
 *
 * Follows wp_insert_post() of WordPress 6.4: the order of hooks, floating draft dates,
 * the "publish with a date a minute or more away becomes future" rule, revisions saved on
 * post_updated, kses for users without unfiltered_html, and slashed input.
 */

declare(strict_types=1);

namespace Laws\Support\Concerns;

use Laws\Support\Kses;
use Laws\Support\Wp_Text;

trait Posts
{
    /** @var array<string, \WP_Post_Type> */
    public array $post_types = [];

    /** @var list<string> hooks that fired for save paths, newest last: see hook_log() */
    public array $hook_log = [];

    private function register_core_post_types(): void
    {
        $this->register_post_type('post', ['label' => 'Posts', 'public' => true, 'publicly_queryable' => true, 'show_ui' => true, 'supports' => ['title', 'editor', 'author', 'thumbnail', 'excerpt', 'custom-fields', 'comments', 'revisions']]);
        $this->register_post_type('page', ['label' => 'Pages', 'public' => true, 'publicly_queryable' => false, 'show_ui' => true, 'hierarchical' => true, 'supports' => ['title', 'editor', 'author', 'thumbnail', 'page-attributes', 'custom-fields', 'comments', 'revisions']]);
        $this->register_post_type('attachment', ['label' => 'Media', 'public' => true, 'show_ui' => true, 'supports' => ['title', 'author', 'comments'], '_edit_link' => 'post.php?post=%d']);
        $this->register_post_type('revision', ['label' => 'Revisions', 'public' => false, '_edit_link' => 'revision.php?revision=%d']);
        $this->register_post_type('wp_block', ['label' => 'Reusable blocks', 'public' => false, 'show_ui' => true, 'supports' => ['title', 'editor', 'revisions']]);
    }

    /** @param array<string, mixed> $args */
    public function register_post_type(string $name, array $args = []): \WP_Post_Type
    {
        return $this->post_types[$name] = new \WP_Post_Type($name, $args);
    }

    public function get_post_type_object(string $type): ?\WP_Post_Type
    {
        return $this->post_types[$type] ?? null;
    }

    public function post_type_exists(string $type): bool
    {
        return isset($this->post_types[$type]);
    }

    public function post_type_supports(string $type, string $feature): bool
    {
        return in_array($feature, $this->post_types[$type]->supports ?? [], true);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, string>|array<string, \WP_Post_Type>
     */
    public function get_post_types(array $args = [], string $output = 'names', string $operator = 'and'): array
    {
        $found = [];
        foreach ($this->post_types as $name => $type) {
            $matches = 0;
            foreach ($args as $key => $value) {
                if (property_exists($type, $key) && $type->$key === $value) {
                    $matches++;
                }
            }
            if ($args === [] || ($operator === 'or' ? $matches > 0 : $matches === count($args))) {
                $found[$name] = $output === 'objects' ? $type : $name;
            }
        }
        return $found;
    }

    // Reading posts

    public function get_post(mixed $post = null): ?\WP_Post
    {
        if ($post instanceof \WP_Post) {
            $post = $post->ID;
        }
        $id = (int) $post;
        return isset($this->blog->posts[$id]) ? clone $this->blog->posts[$id] : null;
    }

    public function get_post_status(mixed $post = null): string|false
    {
        $post = $this->get_post($post);
        if (! $post) {
            return false;
        }
        $status = $post->post_status;
        if ($post->post_type === 'attachment' && $status === 'inherit') {
            if ($post->post_parent === 0 || ! $this->get_post($post->post_parent) || $post->ID === $post->post_parent) {
                $status = 'publish';
            } elseif ($this->get_post_status($post->post_parent) === 'trash') {
                $status = (string) ($this->get_post_meta($post->post_parent, '_wp_trash_meta_status', true) ?: 'publish');
            } else {
                $status = (string) $this->get_post_status($post->post_parent);
            }
        }
        return $this->hooks->apply('get_post_status', $status, [$post]);
    }

    public function get_post_type(mixed $post = null): string|false
    {
        $post = $this->get_post($post);
        return $post ? $post->post_type : false;
    }

    public function get_post_field(string $field, mixed $post = null, string $context = 'display'): mixed
    {
        $post = $this->get_post($post);
        if (! $post || ! property_exists($post, $field)) {
            return '';
        }
        return $post->$field;
    }

    public function post_password_required(mixed $post = null): bool
    {
        $post = $this->get_post($post);
        return $post !== null && $post->post_password !== '';
    }

    public function get_the_title(mixed $post = 0): string
    {
        $post = $this->get_post($post === 0 ? null : $post);
        $title = $post->post_title ?? '';
        if ($post && ! $this->is_admin) {
            if ($post->post_password !== '') {
                $title = sprintf((string) $this->hooks->apply('protected_title_format', 'Protected: %s', [$post]), $title);
            } elseif ($post->post_status === 'private') {
                $title = sprintf((string) $this->hooks->apply('private_title_format', 'Private: %s', [$post]), $title);
            }
        }
        return (string) $this->hooks->apply('the_title', $title, [$post->ID ?? 0]);
    }

    /** Core filters on get_the_excerpt (wp_trim_excerpt) are applied here directly. */
    public function get_the_excerpt(mixed $post = null): string
    {
        $post = $this->get_post($post);
        if (! $post) {
            return '';
        }
        if ($this->post_password_required($post)) {
            return 'There is no excerpt because this is a protected post.';
        }
        $text = $post->post_excerpt;
        if ($text === '') {
            $plain = Wp_Text::strip_all_tags((string) preg_replace('/<!--.*?-->/s', '', $post->post_content));
            $words = preg_split('/[\n\r\t ]+/', $plain, 56, PREG_SPLIT_NO_EMPTY) ?: [];
            $text = count($words) > 55 ? implode(' ', array_slice($words, 0, 55)) . ' [&hellip;]' : implode(' ', $words);
        }
        return (string) $this->hooks->apply('get_the_excerpt', $text, [$post]);
    }

    public function get_permalink(mixed $post = 0): string|false
    {
        $post = $this->get_post($post === 0 ? null : $post);
        if (! $post) {
            return false;
        }
        $key = match ($post->post_type) {
            'page' => 'page_id',
            'attachment' => 'attachment_id',
            default => 'p',
        };
        return (string) $this->hooks->apply('post_link', $this->home_url("?{$key}={$post->ID}"), [$post, false]);
    }

    public function get_edit_post_link(mixed $post = 0, string $context = 'display'): ?string
    {
        $post = $this->get_post($post === 0 ? null : $post);
        if (! $post) {
            return null;
        }
        $action = $post->post_type === 'revision' ? '' : ($context === 'display' ? '&amp;action=edit' : '&action=edit');
        $type = $this->get_post_type_object($post->post_type);
        if (! $type || ! $this->current_user_can('edit_post', $post->ID)) {
            return null;
        }
        $link = $this->admin_url(sprintf($type->_edit_link . $action, $post->ID));
        return (string) $this->hooks->apply('get_edit_post_link', $link, [$post->ID, $context]);
    }

    public function wp_is_post_revision(mixed $post): int|false
    {
        $post = $this->get_post($post);
        return $post && $post->post_type === 'revision' ? $post->post_parent : false;
    }

    public function wp_is_post_autosave(mixed $post): int|false
    {
        $post = $this->get_post($post);
        return $post && str_contains($post->post_name, '-autosave-v') ? $post->post_parent : false;
    }

    // Writing posts

    /**
     * @param array<string, mixed> $postarr slashed, like every WordPress caller passes it
     */
    public function wp_insert_post(array $postarr, bool $wp_error = false, bool $fire_after_hooks = true): int|\WP_Error
    {
        $defaults = [
            'post_author' => $this->current_user_id, 'post_content' => '', 'post_content_filtered' => '', 'post_title' => '', 'post_excerpt' => '',
            'post_status' => 'draft', 'post_type' => 'post', 'comment_status' => '', 'ping_status' => '', 'post_password' => '', 'to_ping' => '',
            'pinged' => '', 'post_parent' => 0, 'menu_order' => 0, 'guid' => '', 'post_date' => '', 'post_date_gmt' => '', 'post_mime_type' => '',
        ];
        $unsanitized = $postarr;
        $postarr = Wp_Text::unslash(array_merge($defaults, $postarr));
        $post_id = (int) ($postarr['ID'] ?? 0);
        $update = $post_id > 0;
        $before = null;
        $previous_status = 'new';
        if ($update) {
            $before = $this->get_post($post_id);
            if (! $before) {
                return $wp_error ? new \WP_Error('invalid_post', 'Invalid post ID.') : 0;
            }
            $previous_status = $before->post_status;
        }

        $type = $postarr['post_type'] === '' ? 'post' : (string) $postarr['post_type'];
        $status = $postarr['post_status'] === '' ? 'draft' : (string) $postarr['post_status'];
        if ($type === 'attachment' && ! in_array($status, ['inherit', 'private', 'trash', 'auto-draft'], true)) {
            $status = 'inherit';
        }
        if (! in_array($status, ['publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit'], true)) {
            $status = 'draft';
        }
        if (! $this->post_type_exists($type)) {
            return $wp_error ? new \WP_Error('invalid_post_type', 'Invalid post type.') : 0;
        }

        $title = (string) $postarr['post_title'];
        $content = (string) $postarr['post_content'];
        $excerpt = (string) $postarr['post_excerpt'];
        if (! $this->current_user_can('unfiltered_html')) {
            $title = Kses::basic($title);
            $excerpt = Kses::basic($excerpt);
            $content = Kses::post($content);
        }

        $name = (string) ($postarr['post_name'] ?? '');
        if ($name === '') {
            $name = in_array($status, ['draft', 'pending', 'auto-draft'], true) ? '' : Wp_Text::sanitize_title($title);
        } else {
            $name = Wp_Text::sanitize_title($name);
        }
        if ($name !== '' && $type !== 'revision') {
            $name = $this->unique_post_slug($name, $post_id, $type);
        }

        $floating = in_array($status, ['draft', 'pending', 'auto-draft'], true);
        $date = (string) $postarr['post_date'];
        $date_gmt = (string) $postarr['post_date_gmt'];
        if ($date === '' || $date === '0000-00-00 00:00:00') {
            $date = $date_gmt === '' || $date_gmt === '0000-00-00 00:00:00' ? $this->mysql_time() : $date_gmt;
        }
        if ($date_gmt === '' || $date_gmt === '0000-00-00 00:00:00') {
            $date_gmt = $floating ? '0000-00-00 00:00:00' : $date;
        }
        if ($type !== 'attachment') {
            $diff = strtotime($date_gmt . ' UTC') - $this->now;
            if ($status === 'publish' && $date_gmt !== '0000-00-00 00:00:00' && $diff >= 60) {
                $status = 'future';
            } elseif ($status === 'future' && $diff < 60) {
                $status = 'publish';
            }
        }
        $modified = $this->mysql_time();
        $author = (string) abs((int) $postarr['post_author']);

        $data = [
            'post_author' => $author, 'post_date' => $date, 'post_date_gmt' => $date_gmt, 'post_content' => $content, 'post_content_filtered' => (string) $postarr['post_content_filtered'],
            'post_title' => $title, 'post_excerpt' => $excerpt, 'post_status' => $status, 'post_type' => $type, 'comment_status' => (string) ($postarr['comment_status'] ?: 'open'),
            'ping_status' => (string) ($postarr['ping_status'] ?: 'open'), 'post_password' => (string) $postarr['post_password'], 'post_name' => $name, 'to_ping' => (string) $postarr['to_ping'],
            'pinged' => (string) $postarr['pinged'], 'post_modified' => $modified, 'post_modified_gmt' => $modified, 'post_parent' => (int) $postarr['post_parent'],
            'menu_order' => (int) $postarr['menu_order'], 'post_mime_type' => (string) $postarr['post_mime_type'], 'guid' => (string) $postarr['guid'],
        ];
        $data = $this->hooks->apply('wp_insert_post_data', $data, [$postarr, $unsanitized, $update]);
        $data = Wp_Text::unslash($data);

        if ($update) {
            $this->hooks->run_action('pre_post_update', [$post_id, $data]);
            $post = new \WP_Post(['ID' => $post_id] + $data + $before->to_array());
        } else {
            $post_id = $this->blog->next_id++;
            $post = new \WP_Post(['ID' => $post_id] + $data);
            if ($post->guid === '') {
                $post->guid = $this->home_url("?p={$post_id}");
            }
        }
        $this->blog->posts[$post_id] = $post;

        if ($type === 'post') {
            $cats = isset($postarr['post_category']) && is_array($postarr['post_category']) ? array_filter(array_map('intval', $postarr['post_category'])) : [];
            if ($cats === [] && ! $update) {
                $cats = [(int) $this->get_option('default_category', 1)];
            }
            if ($cats !== []) {
                $this->set_object_terms($post_id, array_values($cats), 'category');
            }
            if (isset($postarr['tags_input'])) {
                $tags = is_array($postarr['tags_input']) ? $postarr['tags_input'] : explode(',', (string) $postarr['tags_input']);
                $this->set_object_terms($post_id, array_map('trim', array_map('strval', $tags)), 'post_tag');
            }
        }
        foreach ((array) ($postarr['meta_input'] ?? []) as $key => $value) {
            $this->update_post_meta($post_id, (string) $key, Wp_Text::slash($value));
        }

        $post = $this->get_post($post_id);
        if ($type === 'attachment') {
            $this->hooks->run_action($update ? 'edit_attachment' : 'add_attachment', [$post_id]);
            return $post_id;
        }
        $this->wp_transition_post_status($status, $previous_status, $post);
        if ($update) {
            $this->hooks->run_action("edit_post_{$type}", [$post_id, $post]);
            $this->hooks->run_action('edit_post', [$post_id, $post]);
            $this->hooks->run_action('post_updated', [$post_id, $this->get_post($post_id), $before]);
        }
        $this->hooks->run_action("save_post_{$type}", [$post_id, $post, $update]);
        $this->hooks->run_action('save_post', [$post_id, $post, $update]);
        $this->hooks->run_action('wp_insert_post', [$post_id, $post, $update]);
        if ($fire_after_hooks && $type !== 'revision') {
            $this->hooks->run_action('wp_after_insert_post', [$post, $update, $before]);
        }
        return $post_id;
    }

    /**
     * @param array<string, mixed>|\WP_Post $postarr
     */
    public function wp_update_post(array|\WP_Post $postarr = [], bool $wp_error = false, bool $fire_after_hooks = true): int|\WP_Error
    {
        $postarr = $postarr instanceof \WP_Post ? $postarr->to_array() : $postarr;
        $existing = $this->get_post($postarr['ID'] ?? 0);
        if (! $existing) {
            return $wp_error ? new \WP_Error('invalid_post', 'Invalid post ID.') : 0;
        }
        // Core: a post with a trashed status is restored through wp_untrash_post, a floating draft date is cleared.
        $clear_date = in_array($existing->post_status, ['draft', 'pending', 'auto-draft'], true) && empty($postarr['edit_date']) && $existing->post_date_gmt === '0000-00-00 00:00:00';
        $merged = Wp_Text::slash($existing->to_array());
        $cats = isset($postarr['post_category']) && is_array($postarr['post_category']) && $postarr['post_category'] !== [] ? $postarr['post_category'] : null;
        $merged = array_merge($merged, $postarr);
        if ($cats === null) {
            unset($merged['post_category']);
        }
        if ($clear_date) {
            $merged['post_date'] = $this->mysql_time();
            $merged['post_date_gmt'] = '';
        }
        return $this->wp_insert_post($merged, $wp_error, $fire_after_hooks);
    }

    public function wp_transition_post_status(string $new, string $old, \WP_Post $post): void
    {
        $this->hooks->run_action('transition_post_status', [$new, $old, $post]);
        $this->hooks->run_action("{$old}_to_{$new}", [$post]);
        $this->hooks->run_action("{$new}_{$post->post_type}", [$post->ID, $post]);
    }

    /** Core publishes a scheduled post this way: no revision, but the same hooks. */
    public function wp_publish_post(mixed $post): void
    {
        $post = $this->get_post($post);
        if (! $post || $post->post_status === 'publish') {
            return;
        }
        $old = $post->post_status;
        $this->blog->posts[$post->ID]->post_status = 'publish';
        $post = $this->get_post($post->ID);
        $this->wp_transition_post_status('publish', $old, $post);
        $this->hooks->run_action("edit_post_{$post->post_type}", [$post->ID, $post]);
        $this->hooks->run_action('edit_post', [$post->ID, $post]);
        $this->hooks->run_action("save_post_{$post->post_type}", [$post->ID, $post, true]);
        $this->hooks->run_action('save_post', [$post->ID, $post, true]);
        $this->hooks->run_action('wp_insert_post', [$post->ID, $post, true]);
    }

    public function wp_trash_post(int $post_id): \WP_Post|false|null
    {
        $post = $this->get_post($post_id);
        if (! $post || $post->post_status === 'trash') {
            return $post ? false : null;
        }
        $this->hooks->run_action('wp_trash_post', [$post_id, $post->post_status]);
        $this->add_post_meta($post_id, '_wp_trash_meta_status', $post->post_status);
        $this->add_post_meta($post_id, '_wp_trash_meta_time', $this->now);
        $this->wp_update_post(['ID' => $post_id, 'post_status' => 'trash']);
        $this->hooks->run_action('trashed_post', [$post_id, $post->post_status]);
        return $this->get_post($post_id);
    }

    /** Since WordPress 5.6 an untrashed post comes back as a draft. */
    public function wp_untrash_post(int $post_id): \WP_Post|false|null
    {
        $post = $this->get_post($post_id);
        if (! $post || $post->post_status !== 'trash') {
            return $post ? false : null;
        }
        $this->hooks->run_action('untrash_post', [$post_id, 'trash']);
        $this->wp_update_post(['ID' => $post_id, 'post_status' => 'draft']);
        $this->delete_post_meta($post_id, '_wp_trash_meta_status');
        $this->delete_post_meta($post_id, '_wp_trash_meta_time');
        $this->hooks->run_action('untrashed_post', [$post_id, 'trash']);
        return $this->get_post($post_id);
    }

    public function wp_delete_post(int $post_id, bool $force = false): \WP_Post|false|null
    {
        $post = $this->get_post($post_id);
        if (! $post) {
            return null;
        }
        if (! $force && in_array($post->post_type, ['post', 'page'], true) && $post->post_status !== 'trash') {
            return $this->wp_trash_post($post_id);
        }
        $this->hooks->run_action('before_delete_post', [$post_id, $post]);
        $this->hooks->run_action('delete_post', [$post_id, $post]);
        foreach ($this->blog->posts as $id => $child) {
            if ($child->post_parent === $post_id && in_array($child->post_type, ['revision'], true)) {
                unset($this->blog->posts[$id], $this->blog->meta[$id], $this->blog->relationships[$id]);
            }
        }
        unset($this->blog->posts[$post_id], $this->blog->meta[$post_id], $this->blog->relationships[$post_id], $this->blog->files[$post_id]);
        $this->wp_unschedule_hook_for_post($post_id);
        $this->hooks->run_action('deleted_post', [$post_id, $post]);
        $this->hooks->run_action('after_delete_post', [$post_id, $post]);
        return $post;
    }

    private function wp_unschedule_hook_for_post(int $post_id): void
    {
        $this->wp_clear_scheduled_hook('publish_future_post', [$post_id]);
    }

    private function mysql_time(): string
    {
        return gmdate('Y-m-d H:i:s', $this->now);
    }

    private function unique_post_slug(string $slug, int $post_id, string $type): string
    {
        $candidate = $slug;
        for ($i = 2; $i < 1000; $i++) {
            $taken = false;
            foreach ($this->blog->posts as $other) {
                if ($other->ID !== $post_id && $other->post_name === $candidate && $other->post_type === $type && $other->post_status !== 'trash') {
                    $taken = true;
                    break;
                }
            }
            if (! $taken) {
                return $candidate;
            }
            $candidate = "{$slug}-{$i}";
        }
        return $candidate;
    }

    /** Core hooks: revisions on post_updated, scheduling of future posts. Registered again for every request. */
    private function register_post_core_hooks(): void
    {
        $this->hooks->add('post_updated', fn (int $id) => $this->wp_save_post_revision($id), 10, 1);
        foreach (['post', 'page'] as $type) {
            $this->hooks->add("future_{$type}", function (int $id, \WP_Post $post): void {
                $this->wp_clear_scheduled_hook('publish_future_post', [$id]);
                $this->wp_schedule_single_event((int) strtotime($post->post_date_gmt . ' UTC'), 'publish_future_post', [$id]);
            }, 5, 2);
        }
        $this->hooks->add('publish_future_post', function (int $id): void {
            $post = $this->get_post($id);
            if (! $post || $post->post_status !== 'future') {
                return;
            }
            $time = (int) strtotime($post->post_date_gmt . ' UTC');
            if ($time > $this->now) {
                $this->wp_clear_scheduled_hook('publish_future_post', [$id]);
                $this->wp_schedule_single_event($time, 'publish_future_post', [$id]);
                return;
            }
            $this->wp_publish_post($id);
        });
    }

    public function wp_save_post_revision(int $post_id): ?int
    {
        $post = $this->get_post($post_id);
        if (! $post || $post->post_status === 'auto-draft' || ! $this->post_type_supports($post->post_type, 'revisions')) {
            return null;
        }
        $last = null;
        foreach ($this->blog->posts as $other) {
            if ($other->post_type === 'revision' && $other->post_parent === $post_id) {
                $last = $other;
            }
        }
        if ($last && $last->post_title === $post->post_title && $last->post_content === $post->post_content && $last->post_excerpt === $post->post_excerpt) {
            return null;
        }
        $revision = Wp_Text::slash($post->to_array());
        unset($revision['ID']);
        $revision['post_type'] = 'revision';
        $revision['post_status'] = 'inherit';
        $revision['post_name'] = "{$post_id}-revision-v1";
        $revision['post_parent'] = $post_id;
        $revision_id = $this->wp_insert_post($revision, false, false);
        return is_int($revision_id) && $revision_id > 0 ? $revision_id : null;
    }

    /** @return list<\WP_Post> */
    public function revisions_of(int $post_id): array
    {
        return array_values(array_map(fn (\WP_Post $p): \WP_Post => clone $p, array_filter($this->blog->posts, static fn (\WP_Post $p): bool => $p->post_type === 'revision' && $p->post_parent === $post_id)));
    }

    // Post meta. The metadata API expects slashed values and unslashes them, so a backslash is lost like in core.

    private function meta_target(int $post_id): int
    {
        $parent = $this->wp_is_post_revision($post_id);
        return $parent ?: $post_id;
    }

    public function add_post_meta(int $post_id, string $key, mixed $value, bool $unique = false): int|false
    {
        $post_id = $this->meta_target($post_id);
        if ($post_id < 1 || ! isset($this->blog->posts[$post_id])) {
            return false;
        }
        $key = Wp_Text::unslash($key);
        $value = Wp_Text::unslash($value);
        if ($unique && ! empty($this->blog->meta[$post_id][$key])) {
            return false;
        }
        $this->hooks->run_action('add_post_meta', [$post_id, $key, $value]);
        $this->blog->meta[$post_id][$key][] = Wp_Text::to_db($value);
        $this->hooks->run_action('added_post_meta', [count($this->blog->meta[$post_id][$key]), $post_id, $key, $value]);
        return count($this->blog->meta[$post_id][$key]);
    }

    public function update_post_meta(int $post_id, string $key, mixed $value, mixed $prev_value = ''): int|bool
    {
        $post_id = $this->meta_target($post_id);
        if ($post_id < 1 || ! isset($this->blog->posts[$post_id])) {
            return false;
        }
        $key = Wp_Text::unslash($key);
        $value = Wp_Text::unslash($value);
        if (empty($this->blog->meta[$post_id][$key])) {
            return $this->add_post_meta($post_id, $key, Wp_Text::slash($value));
        }
        $stored = Wp_Text::to_db($value);
        $old = $this->blog->meta[$post_id][$key];
        if ($prev_value === '' && count($old) === 1 && $old[0] === $stored) {
            return false;
        }
        $this->hooks->run_action('update_post_meta', [0, $post_id, $key, $value]);
        $this->blog->meta[$post_id][$key] = $prev_value === '' ? array_fill(0, count($old), $stored) : array_map(static fn (string $v): string => $v === Wp_Text::to_db(Wp_Text::unslash($prev_value)) ? $stored : $v, $old);
        $this->hooks->run_action('updated_post_meta', [0, $post_id, $key, $value]);
        return true;
    }

    public function delete_post_meta(int $post_id, string $key, mixed $value = ''): bool
    {
        $post_id = $this->meta_target($post_id);
        $key = Wp_Text::unslash($key);
        if (empty($this->blog->meta[$post_id][$key])) {
            return false;
        }
        $this->hooks->run_action('delete_post_meta', [[], $post_id, $key, $value]);
        if ($value === '') {
            unset($this->blog->meta[$post_id][$key]);
        } else {
            $needle = Wp_Text::to_db(Wp_Text::unslash($value));
            $this->blog->meta[$post_id][$key] = array_values(array_filter($this->blog->meta[$post_id][$key], static fn (string $v): bool => $v !== $needle));
            if ($this->blog->meta[$post_id][$key] === []) {
                unset($this->blog->meta[$post_id][$key]);
            }
        }
        $this->hooks->run_action('deleted_post_meta', [[], $post_id, $key, $value]);
        return true;
    }

    public function delete_post_meta_by_key(string $key): bool
    {
        $found = false;
        foreach ($this->blog->meta as $id => $keys) {
            if (isset($keys[$key])) {
                unset($this->blog->meta[$id][$key]);
                $found = true;
            }
        }
        return $found;
    }

    public function get_post_meta(int $post_id, string $key = '', bool $single = false): mixed
    {
        $all = $this->blog->meta[$post_id] ?? [];
        if ($key === '') {
            return array_map(static fn (array $values): array => $values, $all);
        }
        $values = array_map(static fn (string $v): mixed => Wp_Text::from_db($v), $all[$key] ?? []);
        if ($single) {
            return $values[0] ?? '';
        }
        return $values;
    }

    public function metadata_exists(string $type, int $id, string $key): bool
    {
        return $type === 'post' && isset($this->blog->meta[$id][$key]);
    }

    // Terms

    /** @param list<int|string> $terms ids for category, names for post_tag */
    public function set_object_terms(int $post_id, array $terms, string $taxonomy): void
    {
        $ids = [];
        foreach ($terms as $term) {
            if (is_int($term) || ctype_digit((string) $term) && $taxonomy === 'category') {
                if (isset($this->blog->terms[$taxonomy][(int) $term])) {
                    $ids[] = (int) $term;
                }
                continue;
            }
            $name = (string) $term;
            if ($name === '') {
                continue;
            }
            $slug = Wp_Text::sanitize_title($name);
            $existing = null;
            foreach ($this->blog->terms[$taxonomy] ?? [] as $t) {
                if ($t['slug'] === $slug) {
                    $existing = $t['term_id'];
                }
            }
            if ($existing === null) {
                $existing = $this->blog->next_term++;
                $this->blog->terms[$taxonomy][$existing] = ['term_id' => $existing, 'name' => $name, 'slug' => $slug];
            }
            $ids[] = $existing;
        }
        $this->blog->relationships[$post_id][$taxonomy] = array_values(array_unique($ids));
    }

    /** @return list<int> */
    public function post_term_ids(int $post_id, string $taxonomy): array
    {
        return $this->blog->relationships[$post_id][$taxonomy] ?? [];
    }

    /** @return list<string> */
    public function post_term_names(int $post_id, string $taxonomy): array
    {
        return array_map(fn (int $id): string => $this->blog->terms[$taxonomy][$id]['name'], $this->post_term_ids($post_id, $taxonomy));
    }

    /** @return array{term_id: int, term_taxonomy_id: int}|int|null */
    public function term_exists(int|string $term, string $taxonomy = '', int $parent = 0): array|int|null
    {
        if ($term === 0 || $term === '0') {
            return 0;
        }
        foreach ($this->blog->terms as $tax => $terms) {
            if ($taxonomy !== '' && $tax !== $taxonomy) {
                continue;
            }
            foreach ($terms as $t) {
                if (is_int($term) || ctype_digit((string) $term) ? $t['term_id'] === (int) $term : ($t['slug'] === Wp_Text::sanitize_title((string) $term) || $t['name'] === $term)) {
                    return ['term_id' => $t['term_id'], 'term_taxonomy_id' => $t['term_id']];
                }
            }
        }
        return null;
    }

    // Queries

    /**
     * @param array<string, mixed> $args
     * @return list<\WP_Post|int>
     */
    public function get_posts(array $args = []): array
    {
        $types = $args['post_type'] ?? 'post';
        $types = $types === 'any' ? array_keys($this->get_post_types(['public' => true])) : (array) $types;
        $status = $args['post_status'] ?? 'publish';
        $statuses = $status === 'any' ? ['publish', 'future', 'draft', 'pending', 'private', 'inherit'] : (array) $status;
        $meta = $args['meta_query'] ?? [];
        if (isset($args['meta_key'])) {
            $meta[] = ['key' => $args['meta_key'], 'value' => $args['meta_value'] ?? null];
        }
        $out = [];
        foreach ($this->blog->posts as $post) {
            if (! in_array($post->post_type, $types, true) || ! in_array($post->post_status, $statuses, true)) {
                continue;
            }
            if (isset($args['post_parent']) && $post->post_parent !== (int) $args['post_parent']) {
                continue;
            }
            if (isset($args['author']) && (int) $post->post_author !== (int) $args['author']) {
                continue;
            }
            if (isset($args['include']) && ! in_array($post->ID, array_map('intval', (array) $args['include']), true)) {
                continue;
            }
            foreach ($meta as $clause) {
                if (! is_array($clause) || ! isset($clause['key'])) {
                    continue;
                }
                $values = $this->blog->meta[$post->ID][$clause['key']] ?? [];
                $want = $clause['value'] ?? null;
                if ($values === [] || ($want !== null && ! in_array(Wp_Text::to_db($want), $values, true))) {
                    continue 2;
                }
            }
            $out[] = $post;
        }
        $orderby = (string) ($args['orderby'] ?? 'date');
        $desc = strtoupper((string) ($args['order'] ?? 'DESC')) !== 'ASC';
        usort($out, function (\WP_Post $a, \WP_Post $b) use ($orderby, $desc): int {
            $cmp = match ($orderby) {
                'title' => strcmp($a->post_title, $b->post_title),
                'modified' => strcmp($a->post_modified, $b->post_modified),
                'ID' => $a->ID <=> $b->ID,
                default => strcmp($a->post_date, $b->post_date) ?: $a->ID <=> $b->ID,
            };
            return $desc ? -$cmp : $cmp;
        });
        $limit = (int) ($args['numberposts'] ?? $args['posts_per_page'] ?? 5);
        if ($limit > 0) {
            $out = array_slice($out, 0, $limit);
        }
        return array_values(($args['fields'] ?? '') === 'ids' ? array_map(static fn (\WP_Post $p): int => $p->ID, $out) : array_map(static fn (\WP_Post $p): \WP_Post => clone $p, $out));
    }

    // Thumbnails

    public function set_post_thumbnail(mixed $post, int $thumbnail_id): int|bool
    {
        $post = $this->get_post($post);
        $thumb = $this->get_post($thumbnail_id);
        if (! $post || ! $thumb || $thumb->post_type !== 'attachment' || ! str_starts_with($thumb->post_mime_type, 'image/')) {
            return false;
        }
        return $this->update_post_meta($post->ID, '_thumbnail_id', $thumbnail_id);
    }

    public function get_post_thumbnail_id(mixed $post = null): int|false
    {
        $post = $this->get_post($post);
        return $post ? (int) $this->get_post_meta($post->ID, '_thumbnail_id', true) : false;
    }
}
