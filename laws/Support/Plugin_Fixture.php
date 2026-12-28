<?php
/**
 * Builds a fresh fake world, activates the plugin in it and gives laws the ways to use it.
 *
 * Every helper that talks to the plugin runs as a new request: WordPress reloads, hooks are
 * registered again by including hoolaha.php, and only stored data (options, meta, posts, cron) carries over.
 * Nothing here calls plugin code except through hooks, as WordPress does.
 */

declare(strict_types=1);

namespace Laws\Support;

use Hoolaha\Data;

final class Plugin_Fixture
{
    private static ?self $active = null;

    public readonly Fake_Wp $wp;

    public readonly Fake_Hoolaha $hoolaha;

    public readonly Fake_Web $web;

    public readonly Fake_Http $http;

    /** Set when a helper ended in wp_die(): the exception, for laws that look at refusals. */
    public ?Wp_Die_Exception $last_died = null;

    /** @var array<string, int> */
    private array $role_users = [];

    private int $depth = 0;

    private int $post_counter = 0;

    /**
     * @param array{multisite?: bool, sites?: int, activate?: bool} $options
     */
    public static function boot(array $options = []): self
    {
        self::$active?->shutdown();
        $fx = new self($options);
        self::$active = $fx;
        return $fx;
    }

    /** @param array{multisite?: bool, sites?: int, activate?: bool} $options */
    private function __construct(array $options)
    {
        $multisite = $options['multisite'] ?? false;
        $this->wp = new Fake_Wp($multisite, $multisite ? ($options['sites'] ?? 2) : 1);
        Fake_Wp::set($this->wp);
        $this->http = $this->wp->http();
        $this->hoolaha = new Fake_Hoolaha($this->wp);
        $this->http->route(Fake_Hoolaha::HOSTS, $this->hoolaha);
        $this->web = new Fake_Web($this->http);
        $this->hoolaha->issue_key(null, 't1', Fake_Hoolaha::CONSTANT_KEY);
        $this->role_users['administrator'] = 1;
        if ($options['activate'] ?? true) {
            $this->activate();
        }
    }

    /** Release the fake world. Laws call this from afterRun(); boot() also does it for the previous world. */
    public function shutdown(): void
    {
        $this->wp->cleanup_temp_files();
        if (Fake_Wp::maybe() === $this->wp) {
            Fake_Wp::set(null);
        }
        if (self::$active === $this) {
            self::$active = null;
        }
    }

    // Requests

    /**
     * Run code as one WordPress request: hooks reset, plugin loaded, the standard lifecycle fired.
     * Pass $as to act as a user for this request only (0 for nobody, as in cron).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function request(string $context, callable $fn, ?int $as = null): mixed
    {
        if ($this->depth > 0) {
            return $fn();
        }
        $saved = [$_GET, $_POST, $_REQUEST, $_SERVER, $this->wp->current_user_id];
        $this->depth++;
        try {
            if ($as !== null) {
                $this->wp->current_user_id = $as;
            }
            $this->wp->begin_request($context);
            $_SERVER['REQUEST_URI'] = $context === 'admin' ? '/wp-admin/' : '/';
            $this->load_plugin();
            foreach (['muplugins_loaded', 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded'] as $tag) {
                $this->wp->hooks->run_action($tag, []);
            }
            return $fn();
        } finally {
            $this->depth--;
            [$_GET, $_POST, $_REQUEST, $_SERVER] = $saved;
            $this->wp->current_user_id = $saved[4];
        }
    }

    /** Include hoolaha.php the way WordPress does on each request. Its define() calls repeat; the warning is the only thing muted. */
    private function load_plugin(): void
    {
        set_error_handler(static fn (int $no, string $str): bool => $no === E_WARNING && str_contains($str, 'already defined'));
        try {
            include dirname(__DIR__, 2) . '/hoolaha.php';
        } finally {
            restore_error_handler();
        }
    }

    /** Plugin activation, as the Plugins screen does it. Runs once from boot(). */
    public function activate(): void
    {
        $this->request('admin', function (): void {
            foreach ($this->wp->activation_hooks as [, $callback]) {
                $callback();
            }
        }, 1);
    }

    /**
     * Run a callable, capturing output and turning wp_die() and redirects into a result.
     *
     * @param callable(): void $fn
     */
    public function capture(callable $fn): Request_Result
    {
        $level = ob_get_level();
        ob_start();
        $redirect = $status = $died = null;
        try {
            $fn();
        } catch (Wp_Redirect_Exception $e) {
            $redirect = $e->location;
            $status = $e->status;
        } catch (Wp_Die_Exception $e) {
            $died = $e;
            echo $e->getMessage();
            $this->last_died = $e;
        } finally {
            $output = '';
            while (ob_get_level() > $level) {
                $output = (string) ob_get_clean() . $output;
            }
        }
        return new Request_Result($output, $redirect, $status, $died);
    }

    // Users

    /** Act as a user of this role (created on first use) for all following requests. Returns the user ID. */
    public function as_user(string $role): int
    {
        $id = $this->user($role);
        $this->wp->wp_set_current_user($id);
        return $id;
    }

    /** The user of a role without switching to it. 'administrator' is user 1 (a super admin on multisite); 'site_admin' is an administrator of the sites who is not; 'super_admin' is a second super admin. */
    public function user(string $role): int
    {
        if (! isset($this->role_users[$role])) {
            $this->role_users[$role] = match ($role) {
                'super_admin' => $this->wp->add_user('administrator', ['login' => 'superadmin', 'super' => true]),
                'site_admin' => $this->wp->add_user('administrator', ['login' => 'siteadmin']),
                default => $this->wp->add_user($role, ['login' => $role]),
            };
        }
        return $this->role_users[$role];
    }

    public function as_visitor(): void
    {
        $this->wp->wp_set_current_user(0);
    }

    // Admin requests

    /**
     * A nonce value in one of these states: valid, stale (more than 24 hours old), wrong_action,
     * other_user, garbage. 'missing' returns null.
     */
    public function nonce(string $state, string $action, ?int $user_id = null): ?string
    {
        return match ($state) {
            'valid' => $this->wp->wp_create_nonce($action, null, $user_id),
            'stale' => $this->wp->wp_create_nonce($action, $this->wp->nonce_tick() - 2, $user_id),
            'wrong_action' => $this->wp->wp_create_nonce('some_other_action', null, $user_id),
            'other_user' => $this->wp->wp_create_nonce($action, null, $this->other_user_id($user_id)),
            'garbage' => 'zzzzzzzzzz',
            'missing' => null,
            default => throw new \InvalidArgumentException("Unknown nonce state {$state}."),
        };
    }

    private function other_user_id(?int $user_id): int
    {
        return ($user_id ?? $this->wp->current_user_id) === $this->user('subscriber') ? $this->user('contributor') : $this->user('subscriber');
    }

    /**
     * POST to admin-post.php?action=... as the current user. The plugin's handler does its own capability
     * and nonce checks; this only supplies the nonce in the state asked for.
     *
     * @param array<string, mixed> $params
     */
    public function admin_post(string $action, array $params = [], string $nonce = 'valid', ?string $nonce_action = null): Request_Result
    {
        $nonce_action ??= $action === 'hoolaha_share_retry' ? 'hoolaha_share_retry_' . (int) ($params['post_id'] ?? 0) : $action;
        $value = $this->nonce($nonce, $nonce_action);
        $fields = $params + ['action' => $action] + ($value !== null ? ['_wpnonce' => $value] : []);
        return $this->capture(fn () => $this->request('admin', function () use ($action, $fields): void {
            $this->set_globals('POST', $fields, $this->wp->admin_url('options-general.php?page=hoolaha'));
            $this->wp->hooks->run_action('admin_init', []);
            $this->wp->hooks->run_action($this->wp->is_user_logged_in() ? "admin_post_{$action}" : "admin_post_nopriv_{$action}", []);
        }));
    }

    /**
     * Submit a settings form to options.php: the nonce and capability checks and the update_option()
     * calls of core, which run the plugin's sanitize callbacks.
     *
     * @param array<string, mixed> $fields form fields by name, e.g. ['hoolaha_api_key' => 'k', 'hoolaha_brand_id' => '...']
     */
    public function save_settings(array $fields, string $nonce = 'valid', string $option_page = 'hoolaha_settings'): Request_Result
    {
        $value = $this->nonce($nonce, "{$option_page}-options");
        $post = $fields + ['option_page' => $option_page, 'action' => 'update'] + ($value !== null ? ['_wpnonce' => $value] : []);
        $referer = $this->wp->admin_url('options-general.php?page=hoolaha');
        return $this->capture(fn () => $this->request('admin', function () use ($post, $option_page, $referer): void {
            $this->set_globals('POST', $post, $referer);
            $wp = $this->wp;
            $wp->hooks->run_action('admin_init', []);
            $wp->check_admin_referer("{$option_page}-options");
            if (! isset($wp->registered_settings[$option_page])) {
                $wp->wp_die("<strong>Error:</strong> The <code>{$option_page}</code> options page is not in the allowed options list.", '', 403);
            }
            $capability = (string) $wp->hooks->apply("option_page_capability_{$option_page}", 'manage_options');
            if (! $wp->current_user_can($capability)) {
                $wp->wp_die('Sorry, you are not allowed to manage these items.', '', 403);
            }
            foreach ($wp->registered_settings[$option_page] as $option) {
                $value = null;
                if (isset($_POST[$option])) {
                    $value = $_POST[$option];
                    if (! is_array($value)) {
                        $value = trim((string) $value);
                    }
                    $value = Wp_Text::unslash($value);
                }
                $wp->update_option($option, $value);
            }
            if ($wp->get_settings_errors() === []) {
                $wp->add_settings_error('general', 'settings_updated', 'Settings saved.', 'success');
            }
            $wp->set_transient('settings_errors', $wp->get_settings_errors(), 30);
            $wp->wp_redirect(Wp_Text::add_query_arg('settings-updated', 'true', $referer));
        }));
    }

    /**
     * Submit the Hoolaha settings form as a browser would: every field of the form is posted, the ones you
     * do not name keep their stored value (the key field is always sent blank, it is masked). Unchecked
     * boxes are left out. Use save_settings() to post exactly the fields you give, which clears the rest.
     *
     * @param array<string, mixed> $changes form fields by name
     */
    public function submit_settings(array $changes = [], string $nonce = 'valid'): Request_Result
    {
        $import = (array) $this->wp->get_option('hoolaha_import_settings', []);
        if (empty($import['disclosure_enabled'])) {
            unset($import['disclosure_enabled']);
        } else {
            $import['disclosure_enabled'] = '1';
        }
        $form = [
            'hoolaha_api_key' => '',
            'hoolaha_brand_id' => (string) $this->wp->get_option('hoolaha_brand_id', ''),
            'hoolaha_import_settings' => $import,
            'hoolaha_share_settings' => (array) $this->wp->get_option('hoolaha_share_settings', []),
        ];
        return $this->save_settings($changes + $form, $nonce);
    }

    /** As an administrator, save a key (and optionally a brand ID) through the settings form. */
    public function connect(string $key, ?string $brand = null): Request_Result
    {
        $this->as_user('administrator');
        return $this->submit_settings(['hoolaha_api_key' => $key] + ($brand === null ? [] : ['hoolaha_brand_id' => $brand]));
    }

    /**
     * Open an admin screen and return what the plugin printed on it (notices, page, footer).
     * $screen is 'plugins', 'dashboard', 'edit-post', a menu slug such as 'hoolaha' or 'hoolaha-articles',
     * or 'post' with $query['post'] set for the editor with its meta boxes. A refusal is returned as the die
     * message and recorded in $last_died.
     *
     * @param array<string, scalar> $query
     */
    public function visit_screen(string $screen, array $query = []): string
    {
        return $this->capture(fn () => $this->request('admin', fn () => $this->render_screen($screen, $query)))->output;
    }

    /** @param array<string, scalar> $query */
    private function render_screen(string $screen, array $query): void
    {
        $wp = $this->wp;
        $_GET = $_REQUEST = $query + ['page' => $screen];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $wp->hooks->run_action('admin_menu', []);
        $wp->hooks->run_action('admin_init', []);
        $settings_parent = false;
        if (isset($wp->menu_pages[$screen])) {
            $page = $wp->menu_pages[$screen];
            if (! $page['allowed']) {
                $wp->wp_die('Sorry, you are not allowed to access this page.', '', 403);
            }
            $wp->screen = new \WP_Screen($page['hook'], $page['hook']);
            $wp->admin_page_title = $page['page_title'];
            $settings_parent = $page['parent'] === 'options-general.php';
        } elseif (in_array($screen, ['plugins', 'dashboard', 'edit-post', 'post'], true)) {
            $wp->screen = new \WP_Screen($screen, $screen === 'edit-post' ? 'edit' : $screen, $screen === 'edit-post' || $screen === 'post' ? 'post' : '');
            unset($_GET['page'], $_REQUEST['page']);
        } else {
            $wp->wp_die("Cannot load {$screen}.", '', 403);
        }
        $post = null;
        if ($screen === 'post') {
            $post = $wp->get_post($query['post'] ?? 0);
            if (! $post || ! $wp->current_user_can('edit_post', $post->ID)) {
                $wp->wp_die('Sorry, you are not allowed to edit this item.', '', 403);
            }
            $wp->screen = new \WP_Screen('post', 'post', $post->post_type);
        }
        $wp->hooks->run_action('current_screen', [$wp->screen]);
        $wp->hooks->run_action('admin_enqueue_scripts', [$wp->screen->id]);
        $wp->hooks->run_action('admin_notices', []);
        $wp->hooks->run_action('all_admin_notices', []);
        if ($settings_parent) {
            $wp->settings_errors();
        }
        if (isset($page)) {
            $wp->hooks->run_action($page['hook'], []);
        }
        if ($post !== null) {
            $wp->hooks->run_action('add_meta_boxes', [$post->post_type, $post]);
            $wp->hooks->run_action("add_meta_boxes_{$post->post_type}", [$post]);
            foreach ($wp->meta_boxes[$post->post_type] ?? [] as $priorities) {
                foreach ($priorities as $boxes) {
                    foreach ($boxes as $box) {
                        echo '<div id="' . Wp_Text::esc_html($box['id']) . '" class="postbox"><h2>' . $box['title'] . '</h2><div class="inside">';
                        ($box['callback'])($post, $box);
                        echo '</div></div>';
                    }
                }
            }
        }
        $wp->hooks->run_action('admin_footer', ['']);
    }

    /**
     * A visitor's page view: the front-end hooks fire and, with a post ID, its content goes through
     * the_content. Returns what hooks printed and what the content filters did to the content.
     * Core's own content filters (wpautop, blocks) are not run, so a difference is the plugin's.
     *
     * @return array{output: string, content: string, raw: string, plugin_changed_content: bool}
     */
    public function front_request(?int $post_id = null): array
    {
        $out = ['output' => '', 'content' => '', 'raw' => '', 'plugin_changed_content' => false];
        $result = $this->capture(function () use ($post_id, &$out): void {
            $this->request('front', function () use ($post_id, &$out): void {
                $wp = $this->wp;
                foreach (['wp', 'template_redirect', 'wp_enqueue_scripts', 'wp_head'] as $tag) {
                    $wp->hooks->run_action($tag, []);
                }
                if ($post_id !== null) {
                    $post = $wp->get_post($post_id);
                    $out['raw'] = $post->post_content ?? '';
                    $out['content'] = (string) $wp->hooks->apply('the_content', $out['raw']);
                    $out['plugin_changed_content'] = $out['content'] !== $out['raw'];
                }
                $wp->hooks->run_action('wp_footer', []);
            });
        });
        $out['output'] = $result->output;
        return $out;
    }

    // Posts

    /**
     * Insert a post as the current user. Direct API call (no capability check, as in core).
     *
     * @param array<string, mixed> $args unslashed WordPress post fields
     */
    public function create_post(array $args = []): int
    {
        $this->post_counter++;
        $args += ['post_title' => "Post {$this->post_counter}", 'post_content' => "<!-- wp:paragraph -->\n<p>Body {$this->post_counter}</p>\n<!-- /wp:paragraph -->", 'post_status' => 'draft', 'post_type' => 'post', 'post_excerpt' => ''];
        $id = $this->request('rest', fn () => $this->wp->wp_insert_post(Wp_Text::slash($args), true));
        if ($id instanceof \WP_Error) {
            throw new \RuntimeException('create_post failed: ' . $id->get_error_message());
        }
        return $id;
    }

    /** @param array<string, mixed> $args */
    public function update_post(int $id, array $args): void
    {
        $this->request('rest', fn () => $this->wp->wp_update_post(Wp_Text::slash(['ID' => $id] + $args), true));
    }

    public function publish_post(int $id): void
    {
        $this->update_post($id, ['post_status' => 'publish']);
    }

    public function set_post_status(int $id, string $status): void
    {
        $this->update_post($id, ['post_status' => $status]);
    }

    /** Schedule a post: status future with a date this many seconds ahead. */
    public function schedule_post(int $id, int $seconds_ahead): void
    {
        $when = gmdate('Y-m-d H:i:s', $this->wp->now + $seconds_ahead);
        $this->update_post($id, ['post_status' => 'future', 'post_date' => $when, 'post_date_gmt' => $when, 'edit_date' => true]);
    }

    public function trash_post(int $id): void
    {
        $this->request('rest', fn () => $this->wp->wp_trash_post($id));
    }

    public function untrash_post(int $id): void
    {
        $this->request('rest', fn () => $this->wp->wp_untrash_post($id));
    }

    public function delete_post(int $id): void
    {
        $this->request('rest', fn () => $this->wp->wp_delete_post($id, true));
    }

    /** Save the post editor form (post.php, action editpost): nonce, capability, the publish rule for contributors, then save_post. */
    public function editor_save(int $post_id, array $fields = [], string $nonce = 'valid', string $share_nonce = 'valid'): Request_Result
    {
        $update_nonce = $this->nonce($nonce, "update-post_{$post_id}");
        $meta_nonce = $this->nonce($share_nonce, 'hoolaha_share_meta');
        $post = $fields + ['post_ID' => $post_id, 'action' => 'editpost']
            + ($update_nonce !== null ? ['_wpnonce' => $update_nonce] : [])
            + ($meta_nonce !== null ? ['hoolaha_share_nonce' => $meta_nonce] : []);
        return $this->capture(fn () => $this->request('admin', function () use ($post_id, $post): void {
            $wp = $this->wp;
            $this->set_globals('POST', $post, $wp->admin_url("post.php?post={$post_id}&action=edit"));
            $wp->hooks->run_action('admin_menu', []);
            $wp->hooks->run_action('admin_init', []);
            $wp->check_admin_referer("update-post_{$post_id}");
            $existing = $wp->get_post($post_id);
            if (! $existing || ! $wp->current_user_can('edit_post', $post_id)) {
                $wp->wp_die('Sorry, you are not allowed to edit this item.', '', 403);
            }
            $status = (string) ($post['post_status'] ?? $existing->post_status);
            if (in_array($status, ['publish', 'future'], true) && ! $wp->current_user_can('publish_posts')) {
                $status = in_array($existing->post_status, ['publish', 'future'], true) ? $existing->post_status : 'pending';
            }
            $data = ['ID' => $post_id, 'post_status' => $status];
            foreach (['post_title', 'post_excerpt', 'post_password'] as $f) {
                if (isset($post[$f])) {
                    $data[$f] = Wp_Text::unslash($_POST[$f]);
                }
            }
            if (isset($post['content'])) {
                $data['post_content'] = Wp_Text::unslash($_POST['content']);
            }
            $wp->wp_update_post(Wp_Text::slash($data));
            $wp->wp_redirect($wp->admin_url("post.php?post={$post_id}&action=edit&message=1"));
        }));
    }

    /** A save_post that core's own capability check never saw (REST, XML-RPC, other code): only the plugin's guards stand in the way. */
    public function raw_save_post(int $post_id, array $fields = [], string $share_nonce = 'valid'): Request_Result
    {
        $meta_nonce = $this->nonce($share_nonce, 'hoolaha_share_meta');
        $post = $fields + ($meta_nonce !== null ? ['hoolaha_share_nonce' => $meta_nonce] : []);
        return $this->capture(fn () => $this->request('admin', function () use ($post_id, $post): void {
            $this->set_globals('POST', $post, $this->wp->admin_url('post.php'));
            $this->wp->hooks->run_action('save_post', [$post_id, $this->wp->get_post($post_id), true]);
            $this->wp->wp_redirect($this->wp->admin_url("post.php?post={$post_id}&action=edit"));
        }));
    }

    // Cron and the clock

    /** Run what wp-cron would run now, as a request with nobody logged in. Returns the number of events run. */
    public function run_due_cron(): int
    {
        return $this->request('cron', fn (): int => $this->wp->run_due_events(), 0);
    }

    public function advance_clock(int $seconds): void
    {
        $this->wp->advance($seconds);
    }

    // Observation

    /** @return list<Http_Request> every request the plugin tried to send, including blocked ones */
    public function traffic(?string $host = null): array
    {
        return $host === null ? $this->http->log : array_values(array_filter($this->http->log, static fn (Http_Request $r): bool => $r->host === strtolower($host)));
    }

    /**
     * The plugin's stored data by the names in Hoolaha\Data, for one site (the current one by default).
     *
     * @return array{options: array<string, mixed>, meta: array<int, array<string, list<mixed>>>, cron: list<array{timestamp: int, hook: string, args: array<mixed>, schedule: string|false}>}
     */
    public function snapshot(?int $blog_id = null): array
    {
        return $this->on_site($blog_id ?? $this->wp->get_current_blog_id(), function (): array {
            $wp = $this->wp;
            $options = [];
            foreach (Data::options() as $name) {
                if (isset($wp->blog->options[$name])) {
                    $options[$name] = $wp->get_option($name);
                }
            }
            $meta = [];
            foreach ($wp->blog->meta as $post_id => $keys) {
                foreach (Data::post_meta() as $key) {
                    if (isset($keys[$key])) {
                        $meta[$post_id][$key] = $wp->get_post_meta($post_id, $key);
                    }
                }
            }
            return ['options' => $options, 'meta' => $meta, 'cron' => array_values(array_filter($wp->cron_events(), static fn (array $e): bool => in_array($e['hook'], [Data::CRON_SHARE, Data::CRON_AUTO_IMPORT], true)))];
        });
    }

    /**
     * Everything the plugin left that Hoolaha\Data does not list: options, post meta keys and cron
     * events whose names start with hoolaha (transients and locks included). Uninstall should remove these too.
     *
     * @return array{options: list<string>, meta: list<string>, cron: list<string>}
     */
    public function unlisted_data(?int $blog_id = null): array
    {
        return $this->on_site($blog_id ?? $this->wp->get_current_blog_id(), function (): array {
            $blog = $this->wp->blog;
            $own = Data::options();
            $options = array_values(array_filter(array_keys($blog->options), static fn (string $n): bool => (bool) preg_match('/^(_transient_(timeout_)?)?hoolaha/', $n) && ! in_array($n, $own, true)));
            $meta_keys = [];
            foreach ($blog->meta as $keys) {
                foreach (array_keys($keys) as $k) {
                    if (str_starts_with($k, '_hoolaha') && ! in_array($k, Data::post_meta(), true)) {
                        $meta_keys[$k] = $k;
                    }
                }
            }
            $cron = array_values(array_unique(array_filter(array_column($this->wp->cron_events(), 'hook'), static fn (string $h): bool => str_starts_with($h, 'hoolaha') && ! in_array($h, [Data::CRON_SHARE, Data::CRON_AUTO_IMPORT], true))));
            return ['options' => $options, 'meta' => array_values($meta_keys), 'cron' => $cron];
        });
    }

    /**
     * Run code with another site current (multisite).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function on_site(int $blog_id, callable $fn): mixed
    {
        if ($blog_id === $this->wp->get_current_blog_id()) {
            return $fn();
        }
        $this->wp->switch_to_blog($blog_id);
        try {
            return $fn();
        } finally {
            $this->wp->restore_current_blog();
        }
    }

    /** Run uninstall.php the way "Delete" on the Plugins screen does, on the main site, as an administrator. */
    public function uninstall(): void
    {
        $this->request('admin', function (): void {
            $this->wp->constants['WP_UNINSTALL_PLUGIN'] = true;
            $GLOBALS['wpdb'] = new Fake_Wpdb();
            try {
                include dirname(__DIR__, 2) . '/uninstall.php';
            } finally {
                $this->wp->constants['WP_UNINSTALL_PLUGIN'] = false;
            }
        }, 1);
    }

    /** Whether wp-config.php defines HOOLAHA_API_KEY (its value is Fake_Hoolaha::CONSTANT_KEY). */
    public function define_key_constant(bool $on): void
    {
        $this->wp->constants['HOOLAHA_API_KEY'] = $on;
    }

    /** Whether wp-config.php defines HOOLAHA_API_BASE_URL (its value is http://staging.hoolaha.example/api: a developer override the plugin must refuse, since only HTTPS may carry the key). */
    public function define_base_url_constant(bool $on): void
    {
        $this->wp->constants['HOOLAHA_API_BASE_URL'] = $on;
    }

    /** Whether wp-config.php defines DISABLE_WP_CRON (true), WP_HTTP_BLOCK_EXTERNAL (true, with an allowed-hosts list that lacks Hoolaha). */
    public function define_constant(string $name, bool $on): void
    {
        $this->wp->constants[$name] = $on;
    }

    /** Whether WP_DEBUG_LOG is on. The plugin then writes its debug lines to $wp->log. */
    public function debug_log(bool $on): void
    {
        $this->wp->constants['WP_DEBUG_LOG'] = $on;
    }

    /** What the Site Health info tab shows: the debug_information filter of core. @return array<string, mixed> */
    public function site_health_info(): array
    {
        return $this->request('admin', function (): array {
            $this->wp->hooks->run_action('admin_init', []);
            return (array) $this->wp->hooks->apply('debug_information', []);
        }, 1);
    }

    /** The suggested privacy policy text plugins registered with wp_add_privacy_policy_content(). @return array<string, string> */
    public function privacy_policy_content(): array
    {
        return $this->request('admin', function (): array {
            $this->wp->hooks->run_action('admin_init', []);
            return $this->wp->privacy_policy;
        }, 1);
    }

    /** Everything in $haystack that looks like the secret, for scans of output and logs. */
    public static function leaks(string $secret, string ...$haystacks): bool
    {
        foreach ($haystacks as $h) {
            if ($secret !== '' && str_contains($h, $secret)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $fields */
    private function set_globals(string $method, array $fields, string $referer): void
    {
        $slashed = Wp_Text::slash($fields);
        $_GET = [];
        $_POST = $method === 'POST' ? $slashed : [];
        $_REQUEST = $slashed;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
        $_SERVER['HTTP_REFERER'] = $referer;
    }
}
