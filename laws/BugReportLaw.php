<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Fake_Hoolaha;
use Laws\Support\Health_Page;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L17: the bug report is local text with stable sections and nothing private in it.
 * Stories F4 (a text to copy), F5 (nothing is sent), F6 (no key, email, site address or post content), F8 (stable sections and codes).
 *
 * The log option is also poisoned directly with a key, an email and the site address, as an older version or another
 * plugin could have written them: the redaction pass must still keep them out.
 */
final class BugReportLaw extends Law
{
    private const TITLES = [...Fake_Hoolaha::HOSTILE, 'Plain title', 'Write to bob@example.org now', 'Visit {host} today', 'Name <carol@mail.example.com>'];

    private const SECTIONS = ['== Versions ==', '== Connection ==', '== Settings ==', '== Schedule ==', '== Active plugins ==', '== Problems found ==', '== Recent log =='];

    private const PLUGIN_SETS = [[], ['akismet/akismet.php'], ['hello.php', 'woocommerce/includes/woocommerce.php', 'my plugin/Main File.php']];

    private Plugin_Fixture $fx;

    private string $key;

    private string $brand;

    private string $host;

    private bool $connected = false;

    private bool $cron_off = false;

    /** @var list<string> */
    private array $plugins = [];

    private int $counter = 0;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->connect_channel($this->brand, 'linkedin');
        $this->fx->wp->update_option('hoolaha_share_settings', ['platforms' => ['linkedin']]);
        $this->fx->as_user('administrator');
        $this->host = (string) parse_url($this->fx->wp->blog->url, PHP_URL_HOST);
        $this->connected = $this->cron_off = false;
        $this->plugins = [];
        $this->counter = 0;
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        return [
            $this->action('connect', [], function (): void {
                $this->fx->connect($this->key, $this->brand);
                $this->connected = true;
            })->when(fn (): bool => ! $this->connected),
            $this->action('revoke_or_restore_key', ['revoke' => Gen::bool()], function (bool $revoke): void {
                $revoke ? $this->fx->hoolaha->revoke_key($this->key) : $this->fx->hoolaha->restore_key($this->key);
                $this->recheck();
            }),
            $this->action('outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
                $this->recheck();
            }),
            $this->action('disable_wp_cron', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->define_constant('DISABLE_WP_CRON', $on);
                $this->cron_off = $on;
            }),
            $this->action('quota', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->publish_quota_exceeded = $on;
            }),
            $this->action('wait', ['seconds' => Gen::choice([60, 1000, 7300, 90000])], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
            $this->action('run_cron', [], function (): void {
                $this->fx->run_due_cron();
            }),
            $this->action('publish', ['title' => Gen::choice(self::TITLES)], function (string $title): void {
                $id = $this->fx->create_post([
                    'post_title' => str_replace('{host}', $this->host, $title),
                    'post_content' => "<!-- wp:paragraph --><p>BODYSECRET-{$this->counter}</p><!-- /wp:paragraph -->",
                    'post_excerpt' => 'EXCERPTSECRET',
                ]);
                ++$this->counter;
                $this->fx->as_user('administrator');
                $this->fx->publish_post($id);
            }),
            $this->action('import', ['title' => Gen::choice(self::TITLES)], function (string $title): void {
                $slug = 'article-' . ++$this->counter;
                $this->fx->hoolaha->add_article($this->brand, $slug, str_replace('{host}', $this->host, $title), "Text BODYSECRET-{$slug}\n");
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_import_article', ['slug' => $slug]);
            }),
            $this->action('set_active_plugins', ['set' => Gen::choice(self::PLUGIN_SETS)], function (array $set): void {
                $this->fx->wp->update_option('active_plugins', $set);
                $this->plugins = array_map(static fn (string $f): string => basename(explode('/', $f)[0], '.php'), $set);
            }),
            // A key in the log can only be recognised while the site knows its key.
            $this->action('poison_log', [], function (): void {
                $site = (string) $this->fx->wp->blog->url;
                $entries = (array) $this->fx->wp->get_option('hoolaha_activity_log', []);
                $entries[] = [
                    'time' => $this->fx->wp->now,
                    'type' => 'share',
                    'message' => "Old line {$this->key} bob@example.org {$site}/secret-post {$this->host} hk_live_000001",
                    'level' => 'problem',
                    'code' => 'unreachable',
                ];
                $this->fx->wp->update_option('hoolaha_activity_log', $entries);
            })->when(fn (): bool => $this->connected),
            $this->action('burst', [], function (): void {
                $this->fx->request('admin', function (): void {
                    for ($i = 1; $i <= 70; $i++) {
                        \Hoolaha\Activity\Log::add('import', "Imported \"Burst {$i}\" as draft.");
                    }
                }, 1);
            }),
            $this->action('clear_log', [], function (): void {
                $this->fx->as_user('administrator');
                $this->assertTrue($this->fx->admin_post('hoolaha_clear_log')->completed(), 'An administrator can clear the log.');
            }),
        ];
    }

    private function recheck(): void
    {
        if ($this->connected) {
            $this->fx->as_user('administrator');
            $this->fx->admin_post('hoolaha_check_connection');
        }
    }

    protected function check(): void
    {
        $this->fx->as_user('administrator');
        $requests = count($this->fx->hoolaha->requests);
        $traffic = count($this->fx->traffic());
        $html = $this->fx->visit_screen('hoolaha-activity');
        $this->assertNull($this->fx->last_died, 'An administrator can open the activity screen.');
        $this->assertSame($requests, count($this->fx->hoolaha->requests), 'F5: building the bug report sends nothing to Hoolaha.');
        $this->assertSame($traffic, count($this->fx->traffic()), 'F5: building the bug report makes no request to any host.');

        $report = Health_Page::report($html);
        $this->assertStringContainsString('readonly', $html, 'F4: the report is in a read-only box.');
        $this->assertStringContainsString('Nothing is sent anywhere', $html, 'F4: the screen says nothing is sent.');

        // F8: every section, in the same order.
        $last = -1;
        foreach (self::SECTIONS as $heading) {
            $at = strpos($report, $heading);
            $this->assertNotFalse($at, "F8: the report has the section {$heading}.");
            $this->assertGreaterThan($last, (int) $at, "F8: {$heading} comes after the section before it.");
            $last = (int) $at;
        }
        foreach (['Plugin: 0.1.0', 'WordPress: ', 'PHP: ', 'Locale: ', 'Multisite: no', 'Site timezone: UTC', 'State: ', 'Brand ID: ', 'Import articles: ', 'Share posts: ', 'Automatic import: ', 'Share approval required: ', 'Disclosure: ', 'Default channels: 1', 'Allowed post types: ', 'DISABLE_WP_CRON: ', 'Now (UTC): '] as $label) {
            $this->assertStringContainsString($label, $report, "F8: the report has the line {$label}");
        }

        // F6: nothing private, whatever got into the data.
        $this->assertFalse(Plugin_Fixture::leaks($this->key, $report), 'F6: the report never holds the API key.');
        $this->assertStringNotContainsString('hk_live_', $report, 'F6: not even the start of a key.');
        $this->assertStringNotContainsString('****', $report, 'F6: no masked key either.');
        $this->assertDoesNotMatchRegularExpression('/[\w.+-]+@[\w-]+\.[\w.]+/', $report, 'F6: no email address in the report.');
        $this->assertStringNotContainsString($this->fx->wp->blog->url, $report, 'F6: no site address in the report.');
        $this->assertStringNotContainsString($this->host, $report, 'F6: no site host in the report.');
        $this->assertStringNotContainsString('BODYSECRET', $report, 'F6: no post content in the report.');
        $this->assertStringNotContainsString('EXCERPTSECRET', $report, 'F6: no excerpt in the report.');

        // The values in the report are the plugin's real state.
        $stored = $this->fx->wp->get_option('hoolaha_connection', []);
        $this->assertStringContainsString('State: ' . ($this->connected && is_array($stored) ? ($stored['state'] ?? 'none') : 'none'), $report, 'F8: the connection state is the stored one.');
        $this->assertStringContainsString('DISABLE_WP_CRON: ' . ($this->cron_off ? 'yes' : 'no'), $report, 'F8: the cron switch is the one in wp-config.');
        $this->assertSame($this->plugins === [] ? '(none)' : implode("\n", array_unique($this->sorted($this->plugins))), $this->between($report, '== Active plugins ==', '== Problems found =='), 'F6: active plugins are folder names only, sorted, with no path or version.');

        $events = [];
        foreach ($this->fx->wp->cron_events() as $event) {
            if (in_array($event['hook'], ['hoolaha_share_post', 'hoolaha_auto_import'], true)) {
                $late = $this->fx->wp->now - $event['timestamp'];
                $events[] = $event['hook'] . ': next ' . gmdate('Y-m-d H:i:s', $event['timestamp']) . ' UTC, ' . ($late > 0 ? 'late by ' . intdiv($late, 60) . ' min' : 'not due yet');
            }
        }
        $lines = array_values(array_filter(explode("\n", $this->between($report, 'Now (UTC)', '== Active plugins =='))));
        array_shift($lines);
        $shown = $events === [] ? ['No Hoolaha task is scheduled.'] : array_slice($events, 0, 20);
        sort($lines);
        sort($shown);
        $this->assertSame($shown, $lines, 'F8: the schedule lists each Hoolaha task with its UTC time and how late it is.');

        // The problems in the report are the ones on the panel, by code.
        $codes = array_column(Health_Page::cards($html), 'code');
        $listed = [];
        foreach (explode("\n", $this->between($report, '== Problems found ==', '== Recent log ==')) as $line) {
            if (preg_match('/^([a-z_]+): \S/', $line, $m)) {
                $listed[] = $m[1];
            }
        }
        $this->assertSame($codes, $listed, 'F8: the report lists the same problems, with their codes, as the panel.');

        // The last 50 log entries, newest first, with ISO UTC time, level and code.
        $log = array_slice(array_reverse((array) $this->fx->wp->get_option('hoolaha_activity_log', [])), 0, 50);
        $expected = array_map(static fn (array $e): string => gmdate('Y-m-d\TH:i:s\Z', $e['time']) . ' ' . $e['level'] . ' ' . ($e['code'] === '' ? '-' : $e['code']), $log);
        $got = [];
        foreach (explode("\n", $this->between($report, '== Recent log ==', "\0")) as $line) {
            if (preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ \w+ \S+) /', $line, $m)) {
                $got[] = $m[1];
            }
        }
        $this->assertSame($expected, $got, 'F8: the recent log holds the last 50 entries, newest first.');
    }

    /** @param list<string> $items @return list<string> */
    private function sorted(array $items): array
    {
        sort($items);

        return $items;
    }

    private function between(string $text, string $from, string $to): string
    {
        $start = strpos($text, $from);
        if ($start === false) {
            return '';
        }
        $start += strlen($from);
        $end = $to === "\0" ? false : strpos($text, $to, $start);

        return trim(substr($text, $start, $end === false ? null : $end - $start));
    }

    protected function runs(): int
    {
        return 30;
    }

    protected function maxActions(): int
    {
        return 12;
    }
}
