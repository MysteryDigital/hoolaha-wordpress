<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Http_Request;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L15 (stories C13, E13, E17, D7): on a multisite network, whoever uses the plugin and whoever visits,
 * the plugin keeps no personal data of users or visitors, each site keeps and uses only its own key,
 * the activity log is per site and holds no personal data, and uninstall leaves nothing behind on any site.
 *
 * Runs on multisite only: a fixture mode cannot be chosen per run without breaking replay.
 * The personal data rule is the same on a single site and is also seen by OutboundDataLaw and UninstallLaw.
 */
final class StoredDataLaw extends Law
{
    private const SITES = [1, 2, 3];

    private Plugin_Fixture $fx;

    /** @var array<int, string> */
    private array $keys = [];

    /** @var array<int, string> */
    private array $brands = [];

    /** @var array<int, bool> */
    private array $connected = [];

    /** @var array<string, int> canary users by role */
    private array $users = [];

    /** @var list<string> logins, emails, display names, visitor addresses and agents */
    private array $personal = [];

    /** @var array<int, list<string>> */
    private array $slugs = [];

    /** @var array<int, list<int>> */
    private array $posts = [];

    private int $serial = 0;

    private bool $uninstalled = false;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot(['multisite' => true, 'sites' => 3]);
        $this->fx->debug_log(true);
        $this->keys = $this->brands = $this->connected = $this->slugs = $this->posts = $this->users = $this->personal = [];
        $this->serial = 0;
        $this->uninstalled = false;
        foreach (self::SITES as $site) {
            $this->keys[$site] = $this->fx->hoolaha->issue_key(null, "t{$site}");
            $this->brands[$site] = $this->fx->hoolaha->add_brand("t{$site}");
            $this->fx->hoolaha->connect_channel($this->brands[$site], 'linkedin', "@site{$site}");
            $this->connected[$site] = false;
            $this->slugs[$site] = $this->posts[$site] = [];
        }
        foreach (['administrator', 'editor', 'author'] as $role) {
            $this->users[$role] = $this->new_user($role);
        }
        $this->new_user('super_admin');
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    private function new_user(string $role): int
    {
        $n = ++$this->serial;
        $login = "canarylogin{$n}x";
        $email = "canary{$n}x@person.test";
        $name = "Canary Name {$n}x";
        array_push($this->personal, $login, $email, $name);
        $blogs = array_fill_keys(self::SITES, $role === 'super_admin' ? 'administrator' : $role);
        return $this->fx->wp->add_user($role === 'super_admin' ? 'administrator' : $role, ['login' => $login, 'email' => $email, 'name' => $name, 'blogs' => $blogs, 'super' => $role === 'super_admin']);
    }

    private function act_as(string $role): void
    {
        $this->fx->wp->wp_set_current_user($this->users[$role]);
    }

    /**
     * Run as one site and return the requests it caused; each must carry that site's own key.
     *
     * @return list<Http_Request>
     */
    private function on_site(int $site, callable $fn): array
    {
        $before = count($this->fx->traffic());
        $this->fx->on_site($site, $fn);
        $sent = array_slice($this->fx->traffic(), $before);
        foreach ($sent as $request) {
            $this->assertSame('Bearer ' . $this->keys[$site], $request->header('Authorization'), "E17: a request made while site {$site} was current must carry the key of site {$site} and no other.");
        }
        return $sent;
    }

    protected function actions(): array
    {
        $site = Gen::choice(self::SITES);
        $live = fn (): bool => ! $this->uninstalled;
        return [
            $this->action('connect', ['site' => $site], function (int $site): void {
                $this->on_site($site, function () use ($site): void {
                    $this->act_as('administrator');
                    $this->fx->submit_settings(['hoolaha_api_key' => $this->keys[$site], 'hoolaha_brand_id' => $this->brands[$site]]);
                });
                $this->connected[$site] = true;
            })->when($live),
            $this->action('disconnect', ['site' => $site], function (int $site): void {
                $this->on_site($site, function (): void {
                    $this->act_as('administrator');
                    $this->fx->admin_post('hoolaha_disconnect');
                });
                $this->connected[$site] = false;
            })->when($live),
            $this->action('set_share_defaults', ['site' => $site], function (int $site): void {
                $this->on_site($site, function (): void {
                    $this->act_as('administrator');
                    $this->fx->submit_settings(['hoolaha_share_settings' => ['platforms' => ['linkedin']]]);
                });
            })->when($live),
            $this->action('create_user', ['role' => Gen::choice(['subscriber', 'contributor', 'author', 'editor'])], function (string $role): void {
                $this->new_user($role);
            })->when($live),
            $this->action('upstream_article', ['site' => $site], function (int $site): void {
                $slug = 'article-' . ++$this->serial;
                $this->fx->hoolaha->add_article($this->brands[$site], $slug);
                $this->slugs[$site][] = $slug;
            })->when($live),
            $this->action('import', ['site' => $site, 'pick' => Gen::int(0, 20)], function (int $site, int $pick): void {
                if ($this->slugs[$site] === []) {
                    return;
                }
                $this->on_site($site, function () use ($site, $pick): void {
                    $this->act_as('editor');
                    $this->fx->admin_post('hoolaha_import_article', ['slug' => $this->slugs[$site][$pick % count($this->slugs[$site])]]);
                });
            })->when($live),
            $this->action('publish_and_share', ['site' => $site, 'who' => Gen::choice(['author', 'editor'])], function (int $site, string $who): void {
                $this->on_site($site, function () use ($site, $who): void {
                    $this->act_as($who);
                    $id = $this->fx->create_post(['post_title' => 'Post ' . ++$this->serial, 'post_author' => $this->users[$who]]);
                    $this->posts[$site][] = $id;
                    $this->fx->editor_save($id, ['hoolaha_share_enabled' => '1', 'hoolaha_share_platforms' => ['linkedin'], 'post_status' => 'publish']);
                });
            })->when($live),
            $this->action('wait_and_cron', ['site' => $site, 'seconds' => Gen::int(1, 3600)], function (int $site, int $seconds): void {
                $this->fx->advance_clock($seconds);
                $this->on_site($site, fn () => $this->fx->run_due_cron());
            })->when($live),
            // The Import and Share code writes these lines (C13); the law writes one directly so uninstall and the scans always have a log to look at.
            $this->action('log_activity', ['site' => $site, 'type' => Gen::choice(['import', 'share'])], function (int $site, string $type): void {
                $this->on_site($site, fn () => $this->fx->request('admin', fn () => \Hoolaha\Activity\Log::add($type, 'Event ' . ++$this->serial . ' <b onclick="x">bold</b>')));
                $entries = (array) $this->fx->on_site($site, fn () => $this->fx->wp->get_option('hoolaha_activity_log', []));
                $this->assertStringNotContainsString('<', (string) end($entries)['message'], 'C13: a log line is stored as plain text.');
            })->when($live),
            // A fatal error inside an import skips its cleanup and leaves the lock option the importer added (E15).
            $this->action('import_crash', ['site' => $site], function (int $site): void {
                $this->on_site($site, fn () => $this->fx->wp->add_option('hoolaha_import_lock_' . md5("crash:{$site}"), $this->fx->wp->now, '', false));
            })->when($live),
            // C13: the log is capped and each line is short, so a busy site never grows an option without bound.
            $this->action('log_flood', ['site' => $site], function (int $site): void {
                $this->on_site($site, fn () => $this->fx->request('admin', function (): void {
                    for ($i = 1; $i <= 230; $i++) {
                        \Hoolaha\Activity\Log::add('share', "Flood {$i} " . str_repeat('x', 400));
                    }
                }));
                $entries = (array) $this->fx->on_site($site, fn () => $this->fx->wp->get_option('hoolaha_activity_log', []));
                $this->assertLessThanOrEqual(200, count($entries), 'C13: the activity log keeps at most 200 lines.');
                $this->assertStringStartsWith('Flood 230 ', (string) end($entries)['message'], 'C13: when the log is full the newest line stays and the oldest go.');
                foreach ($entries as $entry) {
                    $this->assertLessThanOrEqual(300, mb_strlen((string) $entry['message']), 'C13: a log line holds at most 300 characters.');
                }
            })->when($live),
            $this->action('visitor', ['site' => $site, 'n' => Gen::int(1, 200), 'with_post' => Gen::bool()], function (int $site, int $n, bool $with_post): void {
                $ip = "198.51.100.{$n}";
                $agent = "CanaryBrowser/{$n}.0 (visitor{$n}x)";
                array_push($this->personal, $ip, $agent);
                $_SERVER['REMOTE_ADDR'] = $ip;
                $_SERVER['HTTP_USER_AGENT'] = $agent;
                $_COOKIE['comment_author_email_hash'] = "visitor{$n}x@person.test";
                $this->personal[] = "visitor{$n}x@person.test";
                try {
                    $this->on_site($site, function () use ($site, $with_post): void {
                        $this->fx->as_visitor();
                        $this->fx->front_request($with_post && $this->posts[$site] !== [] ? $this->posts[$site][0] : null);
                    });
                } finally {
                    unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'], $_COOKIE['comment_author_email_hash']);
                }
            })->when($live),
            $this->action('view_screens', ['site' => $site, 'who' => Gen::choice(['administrator', 'super_admin']), 'screen' => Gen::choice(['hoolaha', 'hoolaha-articles', 'hoolaha-activity', 'plugins', 'dashboard', 'health'])], function (int $site, string $who, string $screen): void {
                $this->on_site($site, function () use ($site, $who, $screen): void {
                    $who === 'super_admin' ? $this->fx->as_user('super_admin') : $this->act_as('administrator');
                    $out = $screen === 'health' ? json_encode($this->fx->site_health_info()) . json_encode($this->fx->privacy_policy_content()) : $this->fx->visit_screen($screen);
                    foreach ($this->keys as $other => $key) {
                        $this->assertFalse(Plugin_Fixture::leaks($key, (string) $out), "E17: the key of site {$other} must never be printed in full ({$screen} of site {$site} as {$who}); a super admin sees the same masked view.");
                    }
                });
            })->when($live),
            // Failed calls are what the plugin logs (E13): the log line must never name a person.
            $this->action('upstream_fault', ['on' => Gen::bool(), 'kind' => Gen::choice(['outage', 'server_error', 'unauthorized_body'])], function (bool $on, string $kind): void {
                $h = $this->fx->hoolaha;
                match ($kind) {
                    'outage' => $h->outage = $on,
                    'server_error' => $h->force_status = $on ? 503 : null,
                    'unauthorized_body' => $h->force_status = $on ? 401 : null,
                };
            })->when($live),
            // E17: a key sitting in a network option under the plugin's name (planted by something else) is not this site's key.
            $this->action('foreign_network_key', ['site' => $site, 'other' => $site], function (int $site, int $other): void {
                if ($other === $site || $this->connected[$site]) {
                    return;
                }
                $this->fx->wp->update_site_option('hoolaha_api_key', $this->keys[$other]);
                try {
                    $sent = $this->on_site($site, function (): void {
                        $this->act_as('administrator');
                        $this->fx->visit_screen('hoolaha');
                        $this->fx->run_due_cron();
                    });
                    $this->assertSame([], $sent, "E17: site {$site} has no key of its own, so it must send nothing, whatever the network options hold.");
                } finally {
                    unset($this->fx->wp->network_options['hoolaha_api_key']);
                }
            })->when($live),
            $this->action('network_uninstall', [], function (): void {
                $this->fx->uninstall();
                $this->uninstalled = true;
            })->when($live),
        ];
    }

    /** Everything one site stores that carries the plugin's name, as one string. */
    private function stored(int $site): string
    {
        return $this->fx->on_site($site, function (): string {
            $blog = $this->fx->wp->blog;
            $out = [];
            foreach ($blog->options as $name => $value) {
                if (stripos($name, 'hoolaha') !== false) {
                    $out[] = $name . '=' . json_encode($value);
                }
            }
            foreach ($blog->meta as $id => $keys) {
                foreach ($keys as $key => $values) {
                    if (stripos($key, 'hoolaha') !== false) {
                        $out[] = "{$id}:{$key}=" . json_encode($values);
                    }
                }
            }
            foreach ($this->fx->wp->cron_events() as $event) {
                if (stripos($event['hook'], 'hoolaha') !== false) {
                    $out[] = json_encode($event);
                }
            }
            return implode("\n", $out);
        });
    }

    /** All of a site's own stores, for finding another site's key anywhere. */
    private function everything(int $site): string
    {
        return $this->fx->on_site($site, fn (): string => json_encode([$this->fx->wp->blog->options, $this->fx->wp->blog->meta, $this->fx->wp->cron_events(), $this->fx->wp->blog->posts]));
    }

    protected function check(): void
    {
        $wp = $this->fx->wp;
        $exporters = (bool) $this->fx->request('admin', fn () => $wp->hooks->has('wp_privacy_personal_data_exporters'));
        $log = $wp->log_text();
        $network = json_encode($wp->network_options);

        foreach (self::SITES as $site) {
            $stored = $this->stored($site);
            foreach ($this->personal as $value) {
                if (! $exporters) {
                    $this->assertStringNotContainsString($value, $stored, "E13: site {$site} stores personal data ({$value}) in the plugin's options, post meta or cron events, and the plugin has no privacy exporter or eraser for it.");
                }
                $this->assertStringNotContainsString($value, $log, 'E13: the plugin must not write personal data to the debug log.');
                $this->assertStringNotContainsString($value, $network, 'E13: personal data must not reach network options.');
            }

            if ($this->uninstalled) {
                $this->assertSame('', $stored, "D7: after network uninstall nothing of the plugin may remain on site {$site}.");
                continue;
            }

            $this->assertSame($this->connected[$site] ? $this->keys[$site] : '', (string) $this->fx->on_site($site, fn () => $wp->get_option('hoolaha_api_key', '')), "E17: site {$site} stores exactly its own key while connected and none after disconnect.");
            $everything = $this->everything($site);
            foreach ($this->keys as $other => $key) {
                if ($other !== $site) {
                    $this->assertStringNotContainsString($key, $everything, "E17: the key of site {$other} must not be readable from site {$site}.");
                }
            }
            $this->assertStringNotContainsString('hoolaha', strtolower($network), 'E17: the plugin must not keep its settings or key in network-wide options.');
        }
    }

    protected function runs(): int
    {
        return 150;
    }

    protected function maxActions(): int
    {
        return 12;
    }
}
