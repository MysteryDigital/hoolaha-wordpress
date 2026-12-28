<?php
/**
 * An in-memory WordPress, just big enough for the Hoolaha plugin.
 *
 * The global function shims in laws/Support/shims delegate to Fake_Wp::current().
 * State lives in this object and in its Wp_Blog objects (one per site on multisite).
 * The behaviour is a port of WordPress 6.4, see the notes in the concerns for the limits.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Fake_Wp
{
    use Concerns\Options;
    use Concerns\Users;
    use Concerns\Cron;
    use Concerns\Posts;
    use Concerns\Admin;
    use Concerns\Media;

    /** The fake clock starts here (2027-01-15). Never read the real time in a law. */
    public const START = 1_800_000_000;

    private static ?self $current = null;

    public int $now = self::START;

    public Wp_Hooks $hooks;

    /** @var array<int, Wp_Blog> */
    public array $blogs = [];

    public Wp_Blog $blog;

    /** @var list<Wp_Blog> */
    private array $blog_stack = [];

    /** @var array<string, string> */
    public array $network_options = [];

    /** True while code runs as is_admin() would report it. */
    public bool $is_admin = false;

    public string $context = 'front';

    public ?\WP_Screen $screen = null;

    /**
     * Constants the plugin tests with defined(). The values are defined once for the process
     * (see shims/constants.php) and these flags decide whether they "exist" in this run.
     *
     * @var array<string, bool>
     */
    public array $constants = ['HOOLAHA_API_KEY' => false, 'HOOLAHA_API_BASE_URL' => false, 'WP_DEBUG_LOG' => true, 'DOING_AUTOSAVE' => false, 'WP_UNINSTALL_PLUGIN' => false, 'DISABLE_WP_CRON' => false, 'WP_HTTP_BLOCK_EXTERNAL' => false, 'WP_ACCESSIBLE_HOSTS' => true];

    /** @var list<string> lines the plugin wrote with error_log() */
    public array $log = [];

    /** @var list<string> _doing_it_wrong() and deprecation notices */
    public array $notices = [];

    /** @var list<array{location: string, status: int}> */
    public array $redirects = [];

    public ?Fake_Http $http = null;

    public function __construct(public readonly bool $multisite = false, int $sites = 1)
    {
        $this->hooks = new Wp_Hooks();
        for ($i = 1; $i <= ($multisite ? max(1, $sites) : 1); $i++) {
            $this->blogs[$i] = new Wp_Blog($i, $i === 1 ? 'https://example.test' : "https://example.test/site{$i}", "Site {$i}");
        }
        $this->blog = $this->blogs[1];
        $this->register_core_post_types();
        $this->users[1] = ['login' => 'admin', 'email' => 'admin@example.test', 'name' => 'Admin', 'roles' => array_fill_keys(array_keys($this->blogs), 'administrator'), 'super' => true];
        $this->register_post_core_hooks();
    }

    public static function current(): self
    {
        return self::$current ?? throw new \LogicException('No fake WordPress is active. Call Plugin_Fixture::boot() in given().');
    }

    public static function maybe(): ?self
    {
        return self::$current;
    }

    public static function set(?self $wp): void
    {
        self::$current = $wp;
    }

    public function http(): Fake_Http
    {
        return $this->http ??= new Fake_Http($this);
    }

    /**
     * A new request: WordPress loads again, so hooks, registered settings, menus and the current
     * screen start empty. Stored data (options, posts, cron, users) stays.
     */
    public function begin_request(string $context): void
    {
        $this->hooks = new Wp_Hooks();
        $this->registered_settings = $this->setting_args = $this->settings_sections = $this->settings_fields = $this->settings_errors = [];
        $this->menu_pages = $this->meta_boxes = $this->activation_hooks = [];
        $this->screen = null;
        $this->admin_page_title = '';
        $this->context = $context;
        $this->is_admin = $context === 'admin';
        $this->register_post_core_hooks();
    }

    // Time

    public function advance(int $seconds): void
    {
        if ($seconds < 0) {
            throw new \InvalidArgumentException('The fake clock only moves forward.');
        }
        $this->now += $seconds;
    }

    public function current_time(string $type, bool $gmt = false): int|string
    {
        return match ($type) {
            'mysql' => gmdate('Y-m-d H:i:s', $this->now),
            'timestamp', 'U' => $this->now,
            default => gmdate($type, $this->now),
        };
    }

    public function wp_date(string $format, ?int $timestamp = null): string|false
    {
        return gmdate($format, $timestamp ?? $this->now);
    }

    // Multisite

    public function add_site(): int
    {
        $id = max(array_keys($this->blogs)) + 1;
        $this->blogs[$id] = new Wp_Blog($id, "https://example.test/site{$id}", "Site {$id}");
        foreach ($this->users as $uid => $u) {
            if ($u['super']) {
                $this->users[$uid]['roles'][$id] = 'administrator';
            }
        }
        return $id;
    }

    public function switch_to_blog(int $id): bool
    {
        if (! isset($this->blogs[$id])) {
            return false;
        }
        $this->blog_stack[] = $this->blog;
        $this->blog = $this->blogs[$id];
        return true;
    }

    public function restore_current_blog(): bool
    {
        if ($this->blog_stack === []) {
            return false;
        }
        $this->blog = array_pop($this->blog_stack);
        return true;
    }

    public function get_current_blog_id(): int
    {
        return $this->blog->id;
    }

    // Misc

    public function error_log(string $message): void
    {
        $this->log[] = $message;
    }

    public function log_text(): string
    {
        return implode("\n", $this->log);
    }

    public function get_site_option(string $option, mixed $default = false): mixed
    {
        return isset($this->network_options[$option]) ? Wp_Text::from_db($this->network_options[$option]) : $default;
    }

    public function update_site_option(string $option, mixed $value): bool
    {
        $this->network_options[$option] = Wp_Text::to_db($value);
        return true;
    }

    public function get_bloginfo(string $show = ''): string
    {
        return match ($show) {
            'url', 'wpurl', 'home', 'siteurl' => $this->blog->url,
            'name' => (string) $this->get_option('blogname'),
            'admin_email' => (string) $this->get_option('admin_email'),
            'version' => '6.4.3',
            'language' => 'en-US',
            'charset' => 'UTF-8',
            default => (string) $this->get_option('blogdescription'),
        };
    }

    public function wp_parse_url(string $url, int $component = -1): mixed
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }
        if ($component === -1) {
            return $parts;
        }
        $map = [PHP_URL_SCHEME => 'scheme', PHP_URL_HOST => 'host', PHP_URL_PORT => 'port', PHP_URL_USER => 'user', PHP_URL_PASS => 'pass', PHP_URL_PATH => 'path', PHP_URL_QUERY => 'query', PHP_URL_FRAGMENT => 'fragment'];
        $key = $map[$component] ?? null;
        return $key !== null && isset($parts[$key]) ? ($key === 'port' ? (int) $parts[$key] : $parts[$key]) : null;
    }
}
