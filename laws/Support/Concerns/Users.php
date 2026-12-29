<?php
/**
 * Users, roles, capabilities and nonces of the fake WordPress.
 */

declare(strict_types=1);

namespace Laws\Support\Concerns;

use Laws\Support\Wp_Die_Exception;
use Laws\Support\Wp_Text;

trait Users
{
    private const ROLE_CAPS = [
        'subscriber' => ['read'],
        'contributor' => ['read', 'edit_posts', 'delete_posts'],
        // A custom role that can edit others' published posts but may not publish: edit_post is true, publish_posts is not.
        'copy_editor' => ['read', 'edit_posts', 'delete_posts', 'upload_files', 'edit_published_posts', 'edit_others_posts', 'delete_published_posts'],
        'author' => ['read', 'edit_posts', 'delete_posts', 'upload_files', 'edit_published_posts', 'publish_posts', 'delete_published_posts'],
        'editor' => [
            'read', 'edit_posts', 'delete_posts', 'upload_files', 'edit_published_posts', 'publish_posts', 'delete_published_posts',
            'moderate_comments', 'manage_categories', 'manage_links', 'edit_others_posts', 'delete_others_posts', 'edit_private_posts',
            'delete_private_posts', 'read_private_posts', 'edit_pages', 'edit_others_pages', 'edit_published_pages', 'publish_pages',
            'delete_pages', 'delete_others_pages', 'delete_published_pages', 'delete_private_pages', 'edit_private_pages', 'read_private_pages',
            'unfiltered_html',
        ],
        'administrator' => [
            'read', 'edit_posts', 'delete_posts', 'upload_files', 'edit_published_posts', 'publish_posts', 'delete_published_posts',
            'moderate_comments', 'manage_categories', 'manage_links', 'edit_others_posts', 'delete_others_posts', 'edit_private_posts',
            'delete_private_posts', 'read_private_posts', 'edit_pages', 'edit_others_pages', 'edit_published_pages', 'publish_pages',
            'delete_pages', 'delete_others_pages', 'delete_published_pages', 'delete_private_pages', 'edit_private_pages', 'read_private_pages',
            'unfiltered_html', 'manage_options', 'install_plugins', 'activate_plugins', 'edit_plugins', 'delete_plugins', 'update_plugins',
            'list_users', 'create_users', 'edit_users', 'delete_users', 'promote_users', 'remove_users', 'edit_theme_options', 'import',
            'export', 'manage_privacy_options', 'edit_dashboard', 'update_core', 'manage_network_options',
        ],
    ];

    /** @var array<int, array{login: string, email: string, name: string, roles: array<int, string>, super: bool}> */
    public array $users = [];

    public int $current_user_id = 0;

    private int $next_user_id = 2;

    /**
     * Create a user. The role is for the current site; multisite users get it on every site they are added to.
     *
     * @param array{login?: string, email?: string, name?: string, super?: bool, blogs?: array<int, string>} $data
     */
    public function add_user(string $role = 'subscriber', array $data = []): int
    {
        $id = $this->next_user_id++;
        $login = $data['login'] ?? "{$role}{$id}";
        $this->users[$id] = [
            'login' => $login,
            'email' => $data['email'] ?? "{$login}@example.test",
            'name' => $data['name'] ?? ucfirst($login),
            'roles' => $data['blogs'] ?? [$this->blog->id => $role],
            'super' => $data['super'] ?? false,
        ];
        return $id;
    }

    public function set_user_role(int $user_id, string $role, ?int $blog_id = null): void
    {
        $this->users[$user_id]['roles'][$blog_id ?? $this->blog->id] = $role;
    }

    public function wp_set_current_user(int $id): ?\WP_User
    {
        $this->current_user_id = isset($this->users[$id]) ? $id : 0;
        return $this->wp_get_current_user();
    }

    public function get_current_user_id(): int
    {
        return $this->current_user_id;
    }

    public function wp_get_current_user(): \WP_User
    {
        return $this->get_userdata($this->current_user_id) ?: new \WP_User();
    }

    public function get_userdata(int|string $id): \WP_User|false
    {
        $id = (int) $id;
        if (! isset($this->users[$id])) {
            return false;
        }
        $u = $this->users[$id];
        $user = new \WP_User();
        $user->ID = $id;
        $user->user_login = $u['login'];
        $user->user_email = $u['email'];
        $user->display_name = $u['name'];
        $user->user_pass = '$P$B' . md5("pass{$id}");
        $role = $u['roles'][$this->blog->id] ?? null;
        $user->roles = $role === null ? [] : [$role];
        $user->allcaps = array_fill_keys($role === null ? [] : (self::ROLE_CAPS[$role] ?? []), true);
        return $user;
    }

    public function get_user_by(string $field, mixed $value): \WP_User|false
    {
        foreach ($this->users as $id => $u) {
            $match = match ($field) {
                'id', 'ID' => $id === (int) $value,
                'login' => $u['login'] === $value,
                'email' => $u['email'] === $value,
                default => false,
            };
            if ($match) {
                return $this->get_userdata($id);
            }
        }
        return false;
    }

    /**
     * Only what the plugin asks: users of one role on this site, oldest first, as IDs.
     *
     * @param array<string, mixed> $args
     * @return list<int>
     */
    public function get_users(array $args = []): array
    {
        $ids = array_keys(array_filter($this->users, fn (array $u): bool => ! isset($args['role']) || ($u['roles'][$this->blog->id] ?? null) === $args['role']));
        sort($ids);
        return array_slice($ids, 0, (int) ($args['number'] ?? count($ids)));
    }

    public function is_super_admin(?int $id = null): bool
    {
        $id ??= $this->current_user_id;
        if (! isset($this->users[$id])) {
            return false;
        }
        return $this->multisite ? $this->users[$id]['super'] : $this->user_can($id, 'delete_users');
    }

    public function is_user_logged_in(): bool
    {
        return $this->current_user_id > 0;
    }

    public function current_user_can(string $cap, mixed ...$args): bool
    {
        return $this->user_can($this->current_user_id, $cap, ...$args);
    }

    public function user_can(int $user_id, string $cap, mixed ...$args): bool
    {
        if (! isset($this->users[$user_id])) {
            return false;
        }
        $caps = $this->map_meta_cap($cap, $user_id, $args);
        if ($this->multisite && $this->users[$user_id]['super']) {
            return ! in_array('do_not_allow', $caps, true);
        }
        $role = $this->users[$user_id]['roles'][$this->blog->id] ?? null;
        $has = self::ROLE_CAPS[$role] ?? [];
        foreach ($caps as $needed) {
            if ($needed === 'do_not_allow' || ! in_array($needed, $has, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Core map_meta_cap() for the post capabilities the plugin asks about.
     *
     * @param list<mixed> $args
     * @return list<string>
     */
    private function map_meta_cap(string $cap, int $user_id, array $args): array
    {
        if ($cap === 'unfiltered_html') {
            return $this->multisite && ! $this->is_super_admin($user_id) ? ['do_not_allow'] : ['unfiltered_html'];
        }
        if (! in_array($cap, ['edit_post', 'delete_post', 'read_post', 'edit_page', 'delete_page', 'read_page'], true)) {
            return [$cap];
        }
        $post = $this->get_post($args[0] ?? 0);
        if (! $post) {
            return ['do_not_allow'];
        }
        if ($post->post_type === 'revision') {
            $post = $this->get_post($post->post_parent);
            if (! $post) {
                return ['do_not_allow'];
            }
        }
        $suffix = $post->post_type === 'page' ? 'pages' : 'posts';
        $kind = explode('_', $cap)[0];
        $published = in_array($post->post_status, ['publish', 'future'], true);
        $caps = [];
        if ($kind === 'read') {
            if (! in_array($post->post_status, ['private'], true)) {
                return ['read'];
            }
            return (int) $post->post_author === $user_id ? ['read'] : ["read_private_{$suffix}"];
        }
        $verb = $kind;
        if ($post->post_author !== '0' && (int) $post->post_author === $user_id) {
            if ($published) {
                $caps[] = "{$verb}_published_{$suffix}";
            } elseif ($post->post_status === 'trash') {
                $prior = (string) $this->get_post_meta($post->ID, '_wp_trash_meta_status', true);
                $caps[] = in_array($prior, ['publish', 'future'], true) ? "{$verb}_published_{$suffix}" : "{$verb}_{$suffix}";
            } else {
                $caps[] = "{$verb}_{$suffix}";
            }
        } else {
            $caps[] = "{$verb}_others_{$suffix}";
            if ($published) {
                $caps[] = "{$verb}_published_{$suffix}";
            } elseif ($post->post_status === 'private') {
                $caps[] = "{$verb}_private_{$suffix}";
            }
        }
        return $caps;
    }

    // Nonces: the same arithmetic as core, on the fake clock.

    public function nonce_tick(): int
    {
        return (int) ceil($this->now / (86400 / 2));
    }

    public function wp_hash(string $data): string
    {
        return hash_hmac('md5', $data, 'laws-nonce-salt');
    }

    public function wp_create_nonce(string|int $action = -1, ?int $tick = null, ?int $user_id = null): string
    {
        $uid = $user_id ?? $this->current_user_id;
        return substr($this->wp_hash(($tick ?? $this->nonce_tick()) . '|' . $action . '|' . $uid . '|' . $this->session_token($uid)), -12, 10);
    }

    private function session_token(int $uid): string
    {
        return $uid > 0 ? "session-{$uid}" : '';
    }

    /** @return int|false 1 when the nonce is under 12 hours old, 2 when under 24 hours, false otherwise */
    public function wp_verify_nonce(mixed $nonce, string|int $action = -1): int|false
    {
        $nonce = (string) $nonce;
        if ($nonce === '') {
            return false;
        }
        $tick = $this->nonce_tick();
        if (hash_equals($this->wp_create_nonce($action, $tick), $nonce)) {
            return 1;
        }
        if (hash_equals($this->wp_create_nonce($action, $tick - 1), $nonce)) {
            return 2;
        }
        $this->hooks->run_action('wp_verify_nonce_failed', [$nonce, $action, $this->wp_get_current_user(), $this->session_token($this->current_user_id)]);
        return false;
    }

    public function wp_nonce_field(string|int $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true): string
    {
        $field = '<input type="hidden" id="' . Wp_Text::esc_html($name) . '" name="' . Wp_Text::esc_html($name) . '" value="' . $this->wp_create_nonce($action) . '" />';
        if ($referer) {
            $field .= '<input type="hidden" name="_wp_http_referer" value="' . Wp_Text::esc_html($_SERVER['REQUEST_URI'] ?? '') . '" />';
        }
        if ($display) {
            echo $field;
        }
        return $field;
    }

    public function check_admin_referer(string|int $action = -1, string $query_arg = '_wpnonce'): int|false
    {
        $result = isset($_REQUEST[$query_arg]) ? $this->wp_verify_nonce($_REQUEST[$query_arg], $action) : false;
        $adminurl = strtolower($this->admin_url());
        if (! $result && ! ($action === -1 && str_starts_with(strtolower((string) $this->wp_get_referer()), $adminurl))) {
            $this->wp_die('The link you followed has expired.', 'WordPress Failure Notice', ['response' => 403]);
        }
        $this->hooks->run_action('check_admin_referer', [$action, $result]);
        return $result;
    }

    /**
     * @param string|\WP_Error $message
     * @param string|int       $title
     * @param array<string, mixed>|int $args
     */
    public function wp_die(mixed $message = '', string|int $title = '', array|int $args = []): never
    {
        $args = is_int($args) ? ['response' => $args] : $args;
        if (is_int($title)) {
            $args = ['response' => $title] + $args;
            $title = '';
        }
        $text = $message instanceof \WP_Error ? $message->get_error_message() : (string) $message;
        $response = (int) ($args['response'] ?? 500);
        $this->died[] = ['message' => $text, 'title' => (string) $title, 'response' => $response];
        throw new Wp_Die_Exception($text, (string) $title, $response, $message);
    }
}
