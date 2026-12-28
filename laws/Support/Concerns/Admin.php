<?php
/**
 * Admin screens, menus, meta boxes, URLs, redirects and dropdown helpers of the fake WordPress.
 */

declare(strict_types=1);

namespace Laws\Support\Concerns;

use Laws\Support\Wp_Die_Exception;
use Laws\Support\Wp_Redirect_Exception;
use Laws\Support\Wp_Text;

trait Admin
{
    /** @var array<string, array{parent: string, page_title: string, menu_title: string, cap: string, callback: mixed, hook: string, allowed: bool}> slug => registered page */
    public array $menu_pages = [];

    /** @var array<string, array<string, array<string, array<string, array{id: string, title: string, callback: mixed, args: mixed}>>>> screen => context => priority => id => box */
    public array $meta_boxes = [];

    /** @var list<array{string, mixed}> file and callback given to register_activation_hook() */
    public array $activation_hooks = [];

    /** @var array<string, string> plugin name => policy text, as wp_add_privacy_policy_content() records it */
    public array $privacy_policy = [];

    public string $admin_page_title = '';

    /** @var list<array{message: string, title: string, response: int}> */
    public array $died = [];

    public function home_url(string $path = ''): string
    {
        return rtrim($this->blog->url, '/') . ($path === '' ? '' : '/' . ltrim($path, '/'));
    }

    public function site_url(string $path = ''): string
    {
        return $this->home_url($path);
    }

    public function admin_url(string $path = ''): string
    {
        return $this->home_url('wp-admin/' . ltrim($path, '/'));
    }

    public function wp_get_referer(): string|false
    {
        $ref = $_REQUEST['_wp_http_referer'] ?? $_SERVER['HTTP_REFERER'] ?? false;
        return is_string($ref) && $ref !== '' ? stripslashes($ref) : false;
    }

    public function wp_redirect(string $location, int $status = 302): never
    {
        $location = (string) $this->hooks->apply('wp_redirect', $location, [$status]);
        $this->redirects[] = ['location' => $location, 'status' => $status];
        throw new Wp_Redirect_Exception($location, $status);
    }

    /** Core: a location on another host falls back to the admin URL. */
    public function wp_safe_redirect(string $location, int $status = 302): never
    {
        $location = trim((string) preg_replace('|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $location));
        $fallback = (string) $this->hooks->apply('wp_safe_redirect_fallback', $this->admin_url(), [$status]);
        $this->wp_redirect($this->wp_validate_redirect($location, $fallback), $status);
    }

    public function wp_validate_redirect(string $location, string $fallback = ''): string
    {
        $location = trim($location, " \t\n\r\0\x0B");
        if ($location === '') {
            return $fallback;
        }
        if (str_starts_with($location, '//')) {
            $location = 'http:' . $location;
        }
        $parts = parse_url($location);
        if ($parts === false) {
            return $fallback;
        }
        if (! isset($parts['scheme']) && ! isset($parts['host'])) {
            return $location;
        }
        $home = (string) parse_url($this->home_url(), PHP_URL_HOST);
        $allowed = (array) $this->hooks->apply('allowed_redirect_hosts', [$home], [$parts['host'] ?? '']);
        if (isset($parts['scheme']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return $fallback;
        }
        return isset($parts['host']) && in_array(strtolower($parts['host']), array_map('strtolower', $allowed), true) ? $location : $fallback;
    }

    // Menus and screens

    public function add_options_page(string $page_title, string $menu_title, string $cap, string $slug, mixed $callback = ''): string|false
    {
        return $this->add_submenu_page('options-general.php', $page_title, $menu_title, $cap, $slug, $callback);
    }

    public function add_posts_page(string $page_title, string $menu_title, string $cap, string $slug, mixed $callback = ''): string|false
    {
        return $this->add_submenu_page('edit.php', $page_title, $menu_title, $cap, $slug, $callback);
    }

    public function add_menu_page(string $page_title, string $menu_title, string $cap, string $slug, mixed $callback = ''): string
    {
        $hook = 'toplevel_page_' . $slug;
        $this->menu_pages[$slug] = ['parent' => '', 'page_title' => $page_title, 'menu_title' => $menu_title, 'cap' => $cap, 'callback' => $callback, 'hook' => $hook, 'allowed' => $this->current_user_can($cap)];
        return $hook;
    }

    public function add_submenu_page(string $parent, string $page_title, string $menu_title, string $cap, string $slug, mixed $callback = ''): string|false
    {
        $prefix = match ($parent) {
            'options-general.php' => 'settings',
            'edit.php' => 'posts',
            default => (string) preg_replace('/[^a-z0-9_-]/', '-', strtolower(str_replace('.php', '', $parent))),
        };
        $hook = "{$prefix}_page_{$slug}";
        $allowed = $this->current_user_can($cap);
        $this->menu_pages[$slug] = ['parent' => $parent, 'page_title' => $page_title, 'menu_title' => $menu_title, 'cap' => $cap, 'callback' => $callback, 'hook' => $hook, 'allowed' => $allowed];
        if ($callback && $allowed) {
            $this->hooks->add($hook, $callback);
        }
        return $allowed ? $hook : false;
    }

    public function get_current_screen(): ?\WP_Screen
    {
        return $this->screen;
    }

    public function get_admin_page_title(): string
    {
        return $this->admin_page_title;
    }

    /** @param array<string, mixed>|null $args */
    public function add_meta_box(string $id, string $title, mixed $callback, mixed $screen = null, string $context = 'advanced', string $priority = 'default', ?array $args = null): void
    {
        foreach ((array) ($screen ?? 'post') as $s) {
            $this->meta_boxes[(string) $s][$context][$priority][$id] = ['id' => $id, 'title' => $title, 'callback' => $callback, 'args' => $args];
        }
    }

    public function register_activation_hook(string $file, callable $callback): void
    {
        $this->activation_hooks[] = [$file, $callback];
    }

    public function wp_add_privacy_policy_content(string $plugin_name, string $policy_text): void
    {
        if (! $this->is_admin) {
            $this->doing_it_wrong('wp_add_privacy_policy_content', 'The suggested privacy policy content should be added only in wp-admin by using the admin_init (or any later action).');
            return;
        }
        $this->privacy_policy[$plugin_name] = $policy_text;
    }

    public function doing_it_wrong(string $function, string $message): void
    {
        $this->notices[] = "_doing_it_wrong: {$function}: {$message}";
    }

    // Dropdowns

    /** @param array<string, mixed> $args */
    public function wp_dropdown_users(array $args = []): string
    {
        $args += ['name' => 'user', 'id' => '', 'selected' => 0, 'show_option_all' => '', 'capability' => '', 'echo' => true];
        $id = $args['id'] !== '' ? $args['id'] : $args['name'];
        $out = '<select name="' . Wp_Text::esc_html($args['name']) . '" id="' . Wp_Text::esc_html($id) . '">';
        if ($args['show_option_all'] !== '') {
            $out .= '<option value="0">' . Wp_Text::esc_html($args['show_option_all']) . '</option>';
        }
        foreach (array_keys($this->users) as $uid) {
            if ($args['capability'] !== '' && ! $this->user_can($uid, $args['capability'])) {
                continue;
            }
            $u = $this->users[$uid];
            $sel = (int) $args['selected'] === $uid ? " selected='selected'" : '';
            $out .= "<option value='{$uid}'{$sel}>" . Wp_Text::esc_html($u['name']) . '</option>';
        }
        $out .= '</select>';
        if ($args['echo']) {
            echo $out;
        }
        return $out;
    }

    /** @param array<string, mixed> $args */
    public function wp_dropdown_categories(array $args = []): string
    {
        $args += ['name' => 'cat', 'id' => '', 'selected' => 0, 'show_option_all' => '', 'echo' => 1];
        $id = $args['id'] !== '' ? $args['id'] : $args['name'];
        $out = '<select name="' . Wp_Text::esc_html($args['name']) . '" id="' . Wp_Text::esc_html($id) . '" class="postform">';
        if ($args['show_option_all'] !== '') {
            $out .= '<option value="0">' . Wp_Text::esc_html($args['show_option_all']) . '</option>';
        }
        foreach ($this->blog->terms['category'] ?? [] as $term) {
            $sel = (int) $args['selected'] === $term['term_id'] ? ' selected="selected"' : '';
            $out .= '<option class="level-0" value="' . $term['term_id'] . '"' . $sel . '>' . Wp_Text::esc_html($term['name']) . '</option>';
        }
        $out .= '</select>';
        if ($args['echo']) {
            echo $out;
        }
        return $out;
    }

    /** checked(), selected(), disabled() of core. */
    public function checked_selected(mixed $value, mixed $current, bool $display, string $type): string
    {
        $result = (string) $value === (string) $current ? " {$type}='{$type}'" : '';
        if ($display) {
            echo $result;
        }
        return $result;
    }
}
