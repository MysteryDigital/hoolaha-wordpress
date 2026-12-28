<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Fake_Hoolaha;
use Laws\Support\Health_Page;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L16: the health panel says what is wrong in plain words, and says nothing when nothing is wrong.
 * Stories F1 (plain words), F2 (log sentences), F3 (named causes with a fix), F5 (nothing is sent), F6 (no personal data), F7 (bounded, clearable), F8 (codes).
 *
 * The oracle is the world the law built: which switches are on, what the last connection check saw, the fake cron
 * and the stored share results. The plugin must report exactly those causes, plus any cause the log shows over and over.
 */
final class DiagnosticsLaw extends Law
{
    private const TITLES = [...Fake_Hoolaha::HOSTILE, 'Plain title', 'Write to bob@example.org now', 'Visit {host} today', 'Name <carol@mail.example.com>', 'Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle'];

    private const COVERS = ['none', 'ok', 'not_found', 'not_an_image'];

    private const QUOTA_CODES = ['quota_exceeded', 'share_cap_reached'];

    private Plugin_Fixture $fx;

    private string $key;

    private string $brand;

    private string $host;

    private bool $connected = false;

    private bool $revoked = false;

    private bool $outage = false;

    private bool $blocked = false;

    private bool $cron_off = false;

    private bool $linkedin = true;

    private int $article_quota_next = 0;

    private bool $share_quota = false;

    /** @var array{bool, bool} what the last connection check saw: Hoolaha unreachable, key refused */
    private array $seen = [false, false];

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
        $this->connected = $this->revoked = $this->outage = $this->blocked = $this->cron_off = false;
        $this->linkedin = true;
        $this->article_quota_next = 0;
        $this->share_quota = false;
        $this->seen = [false, false];
        $this->counter = 0;
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    /** Ask Hoolaha again, as "Check again" does, so the stored state is what the switches say now. */
    private function probe(): void
    {
        if (! $this->connected) {
            return;
        }
        $this->fx->as_user('administrator');
        $this->assertTrue($this->fx->admin_post('hoolaha_check_connection')->completed(), 'Check again by an administrator must end in a redirect.');
        $this->seen = [$this->outage || $this->blocked, $this->revoked];
    }

    protected function actions(): array
    {
        return [
            $this->action('connect', [], function (): void {
                $this->fx->connect($this->key, $this->brand);
                $this->connected = true;
                $this->seen = [$this->outage || $this->blocked, $this->revoked];
            })->when(fn (): bool => ! $this->connected),
            $this->action('revoke_or_restore_key', ['revoke' => Gen::bool()], function (bool $revoke): void {
                $revoke ? $this->fx->hoolaha->revoke_key($this->key) : $this->fx->hoolaha->restore_key($this->key);
                $this->revoked = $revoke;
                $this->probe();
            }),
            $this->action('outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
                $this->outage = $on;
                $this->probe();
            }),
            $this->action('block_outbound', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->define_constant('WP_HTTP_BLOCK_EXTERNAL', $on);
                $this->blocked = $on;
                $this->probe();
            }),
            $this->action('disable_wp_cron', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->define_constant('DISABLE_WP_CRON', $on);
                $this->cron_off = $on;
            }),
            $this->action('quota', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->publish_quota_exceeded = $on;
                $this->share_quota = $on;
            }),
            $this->action('article_quota_once', [], function (): void {
                $this->fx->hoolaha->fail_next(429, 'spend_cutoff_exceeded', 1, '.md');
                ++$this->article_quota_next;
            }),
            $this->action('channel_upstream', ['connected' => Gen::bool()], function (bool $connected): void {
                $connected ? $this->fx->hoolaha->connect_channel($this->brand, 'linkedin') : $this->fx->hoolaha->disconnect_channel($this->brand, 'linkedin');
                $this->linkedin = $connected;
                // The cached channel list expires after five minutes.
                $this->fx->advance_clock(301);
            }),
            $this->action('wait', ['seconds' => Gen::choice([60, 1000, 7300, 43200, 86400, 90000])], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
            // The edges of the rules: a share task 899 or 901 seconds late, a share waiting 7199 or 7201 seconds, a log line exactly a day old.
            $this->action('late_share', ['late' => Gen::choice([899, 901]), 'title' => Gen::choice(self::TITLES)], function (int $late, string $title): void {
                $this->publish($title);
                $this->fx->advance_clock(60 + $late);
            }),
            $this->action('waiting_share', ['age' => Gen::choice([7199, 7201])], function (int $age): void {
                $this->publish('Waiting post');
                $this->fx->advance_clock($age);
            }),
            $this->action('import_bad_cover', ['title' => Gen::choice(self::TITLES), 'cover' => Gen::choice(['not_found', 'not_an_image'])], fn (string $title, string $cover) => $this->import($title, $cover)),
            // The edge of "a pattern": two bad covers are two warnings, three are one named finding.
            $this->action('bad_covers', ['n' => Gen::choice([2, 3])], function (int $n): void {
                for ($i = 0; $i < $n; $i++) {
                    $this->import('Cover test', 'not_found');
                }
            }),
            $this->action('open_as', ['role' => Gen::choice(['subscriber', 'contributor', 'author', 'editor', 'visitor'])], function (string $role): void {
                $role === 'visitor' ? $this->fx->as_visitor() : $this->fx->as_user($role);
                $html = $this->fx->visit_screen('hoolaha-activity');
                $this->assertNotNull($this->fx->last_died, "F7: {$role} must be refused on the activity screen.");
                $this->assertStringNotContainsString('hoolaha-bug-report', $html, "F6: {$role} never sees the bug report.");
                $this->fx->last_died = null;
                $this->fx->as_user('administrator');
            }),
            $this->action('run_cron', [], fn () => $this->run_cron()),
            $this->action('publish_and_run_cron', ['title' => Gen::choice(self::TITLES)], function (string $title): void {
                $this->publish($title);
                $this->run_cron();
            }),
            // A share is queued, then the key is refused before the job runs.
            $this->action('publish_then_revoke', ['title' => Gen::choice(self::TITLES)], function (string $title): void {
                $this->publish($title);
                $this->fx->hoolaha->revoke_key($this->key);
                $this->revoked = true;
                $this->probe();
                $this->run_cron();
            })->when(fn (): bool => $this->connected),
            // A share is queued, then its channel is disconnected in Hoolaha before the job runs.
            $this->action('publish_then_disconnect_channel', ['title' => Gen::choice(self::TITLES)], function (string $title): void {
                $this->publish($title);
                $this->fx->hoolaha->disconnect_channel($this->brand, 'linkedin');
                $this->linkedin = false;
                $this->fx->advance_clock(301);
                $this->run_cron();
            }),
            $this->action('import_long_title', [], fn () => $this->import(self::TITLES[count(self::TITLES) - 1], 'none')),
            $this->action('publish', ['title' => Gen::choice(self::TITLES)], fn (string $title) => $this->publish($title)),
            $this->action('import', ['title' => Gen::choice(self::TITLES), 'cover' => Gen::choice(self::COVERS)], fn (string $title, string $cover) => $this->import($title, $cover)),
            // F7: only an administrator with a valid nonce clears the log, and nothing but the log goes.
            $this->action('clear_log', ['role' => Gen::choice(['administrator', 'administrator', 'editor', 'contributor', 'subscriber', 'visitor']), 'nonce' => Gen::choice(['valid', 'valid', 'missing', 'stale', 'wrong_action', 'garbage'])], function (string $role, string $nonce): void {
                $role === 'visitor' ? $this->fx->as_visitor() : $this->fx->as_user($role);
                $before = $this->without_log();
                $log_before = $this->fx->wp->get_option('hoolaha_activity_log', []);
                $result = $this->fx->admin_post('hoolaha_clear_log', [], $nonce);
                if ($role === 'administrator' && $nonce === 'valid') {
                    $this->assertTrue($result->completed(), 'F7: an administrator with a valid nonce can clear the log.');
                    $this->assertSame([], (array) $this->fx->wp->get_option('hoolaha_activity_log', []), 'F7: clearing empties the log.');
                } else {
                    $this->assertTrue($result->refused() || $role === 'visitor', "F7: {$role} with a {$nonce} nonce must be refused.");
                    $this->assertSame($log_before, $this->fx->wp->get_option('hoolaha_activity_log', []), "F7: {$role} with a {$nonce} nonce must not clear the log.");
                }
                $this->assertSame($before, $this->without_log(), 'F7: clearing the log touches nothing but the log.');
                $this->fx->as_user('administrator');
                $this->fx->last_died = null;
            }),
            $this->action('burst', [], function (): void {
                $this->fx->request('admin', function (): void {
                    for ($i = 1; $i <= 230; $i++) {
                        \Hoolaha\Activity\Log::problem('share', "Sharing \"Burst {$i} bob@example.org https://example.org/x\" failed", 'cover_failed');
                    }
                }, 1);
            }),
        ];
    }

    private function run_cron(): void
    {
        $before = $this->log();
        // Shares wait a minute after publishing.
        $this->fx->advance_clock(61);
        $this->fx->run_due_cron();
        $this->assert_share_lines($before);
    }

    private function publish(string $title): void
    {
        $id = $this->fx->create_post([
            'post_title' => str_replace('{host}', $this->host, $title),
            'post_content' => "<!-- wp:paragraph --><p>BODYSECRET-{$this->counter}</p><!-- /wp:paragraph -->",
        ]);
        ++$this->counter;
        $this->fx->as_user('administrator');
        $this->fx->publish_post($id);
    }

    private function import(string $title, string $cover): void
    {
        $slug = 'article-' . ++$this->counter;
        $url = null;
        if ($cover === 'ok') {
            $url = $this->fx->web->image("https://img.example/{$slug}.png", 'png');
        } elseif ($cover === 'not_found') {
            $this->fx->web->exist('img.example');
            $url = "https://img.example/missing-{$slug}.png";
        } elseif ($cover === 'not_an_image') {
            $this->fx->web->respond("https://img.example/page-{$slug}.png", 200, '<html>not an image</html>', ['Content-Type' => 'image/png']);
            $url = "https://img.example/page-{$slug}.png";
        }
        $this->fx->hoolaha->add_article($this->brand, $slug, str_replace('{host}', $this->host, $title), "Text BODYSECRET-{$slug}\n", 'An excerpt.', $url);
        $this->fx->as_user('administrator');
        $before = $this->log();
        $healthy = $this->connected && ! $this->outage && ! $this->blocked && ! $this->revoked;
        $this->fx->admin_post('hoolaha_import_article', ['slug' => $slug]);
        $after = $this->log();
        if (! $healthy || count($before) >= 190) {
            return;
        }
        $this->assertCount(count($before) + 1, $after, 'C13/F2: one import writes exactly one log line.');
        $line = end($after);
        if ($this->article_quota_next > 0) {
            --$this->article_quota_next;
            $this->assertSame(['problem', 'quota_exceeded'], [$line['level'], $line['code']], 'F3: a used-up article limit is logged as such.');
        } elseif (in_array($cover, ['not_found', 'not_an_image'], true)) {
            $this->assertSame(['warning', 'cover_failed'], [$line['level'], $line['code']], 'F3: an import whose cover failed says so, as a warning.');
            $this->assertStringContainsString('The post was still created.', $line['message'], 'F2: the line says what to do.');
        } else {
            $this->assertSame(['ok', ''], [$line['level'], $line['code']], 'F2: a good import is an OK line.');
            $this->assertStringStartsWith('Imported "', $line['message'], 'F2: a good import reads as a sentence.');
        }
    }

    private function some_share_failed(): bool
    {
        foreach (array_keys($this->fx->wp->blog->posts) as $id) {
            $result = $this->fx->wp->get_post_meta($id, '_hoolaha_share_result', true);
            if (is_array($result) && ($result['status'] ?? '') === 'failed') {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    private function log(): array
    {
        return array_values((array) $this->fx->wp->get_option('hoolaha_activity_log', []));
    }

    /**
     * What one cron run may log about shares in this world: each line is a sentence with the code of the cause that exists.
     *
     * @param list<array<string, mixed>> $before
     */
    private function assert_share_lines(array $before): void
    {
        $after = $this->log();
        if (count($before) >= 150) {
            return;
        }
        foreach (array_slice($after, count($before)) as $line) {
            if ($this->outage || $this->blocked) {
                // A channel list cached for five minutes can still say the channel is gone while Hoolaha cannot be reached.
                $this->assertContains($line['code'], $this->linkedin ? ['unreachable'] : ['unreachable', 'channel_no_longer_connected'], 'F3: while Hoolaha cannot be reached, a share line says so.');
                $this->assertContains($line['level'], ['warning', 'problem'], 'F2: an unreachable share is a warning while it is retried, a problem at the end.');
                $this->assertTrue($line['level'] === 'warning' || $line['code'] !== 'unreachable' || $this->some_share_failed(), 'F2: while no share has given up, an unreachable share is only a warning.');
            } elseif ($this->revoked) {
                $this->assertSame(['problem', 'scope_missing_share'], [$line['level'], $line['code']], 'F3: with the key refused, a share line says the key cannot share.');
            } elseif (! $this->linkedin) {
                $this->assertSame(['problem', 'channel_no_longer_connected'], [$line['level'], $line['code']], 'F3: a channel that was disconnected upstream is named.');
                $this->assertStringContainsString('the channel was disconnected in Hoolaha. Reconnect it at hoolaha.net, then press Retry.', $line['message'], 'F2: the line says what to do.');
            } elseif ($this->share_quota) {
                $this->assertSame(['warning', 'share_cap_reached'], [$line['level'], $line['code']], 'F3: a used-up sharing limit is named.');
            } else {
                $this->assertSame(['ok', ''], [$line['level'], $line['code']], 'F2: a share that worked is an OK line.');
                $this->assertStringStartsWith('Shared "', $line['message'], 'F2: a good share reads as a sentence.');
            }
            $this->assertStringContainsString('"', $line['message'], 'F2: the line names the post by its title.');
        }
    }

    /** Everything the plugin stores except the log, and what it sent. @return array<string, mixed> */
    private function without_log(): array
    {
        $snapshot = $this->fx->snapshot();
        unset($snapshot['options']['hoolaha_activity_log']);

        return ['plugin' => $snapshot, 'requests' => count($this->fx->hoolaha->requests)];
    }

    /** @return list<string> */
    private function expected(): array
    {
        if (! $this->connected) {
            return ['no_key'];
        }
        $now = $this->fx->wp->now;
        $codes = [];
        if ($this->seen[0]) {
            $codes[] = 'unreachable';
        } elseif ($this->seen[1]) {
            $codes[] = 'unauthorized';
        }
        $this->cron_off && $codes[] = 'cron_disabled';
        $this->blocked && $codes[] = 'outbound_blocked';
        foreach ($this->fx->wp->cron_events() as $event) {
            if (in_array($event['hook'], ['hoolaha_share_post', 'hoolaha_auto_import'], true) && $event['timestamp'] < $now - 900) {
                $codes[] = 'cron_overdue';
                break;
            }
        }
        foreach (array_keys($this->fx->wp->blog->posts) as $id) {
            $result = $this->fx->wp->get_post_meta($id, '_hoolaha_share_result', true);
            if (is_array($result) && in_array($result['status'] ?? '', ['scheduled', 'retrying'], true) && $now - (int) $result['updated_at'] > 7200) {
                $codes[] = 'job_stuck';
                break;
            }
        }
        // The same problem logged again and again in the last day is one named finding; a used-up plan limit is reported at once.
        $counts = [];
        foreach ((array) $this->fx->wp->get_option('hoolaha_activity_log', []) as $entry) {
            if ($entry['level'] !== 'ok' && $entry['code'] !== '' && $entry['code'] !== 'approval_waiting' && $entry['time'] >= $now - 86400) {
                $counts[$entry['code']] = ($counts[$entry['code']] ?? 0) + 1;
            }
        }
        foreach ($counts as $code => $n) {
            if ($n >= (in_array($code, self::QUOTA_CODES, true) ? 1 : 3)) {
                $codes[] = $code;
            }
        }
        $codes = array_unique($codes);
        sort($codes);

        return $codes;
    }

    protected function check(): void
    {
        $this->fx->as_user('administrator');
        $requests = count($this->fx->hoolaha->requests);
        $traffic = count($this->fx->traffic());
        $html = $this->fx->visit_screen('hoolaha-activity');
        $this->assertNull($this->fx->last_died, 'An administrator can open the activity screen.');
        $this->assertSame($requests, count($this->fx->hoolaha->requests), 'F5: rendering the health panel and the bug report sends nothing to Hoolaha.');
        $this->assertSame($traffic, count($this->fx->traffic()), 'F5: rendering the health panel and the bug report makes no request to any host.');

        // F1, F3, F8: exactly the causes that are there, each with a title, a reason, a fix and a code.
        $cards = Health_Page::cards($html);
        $codes = array_column($cards, 'code');
        sort($codes);
        $expected = $this->expected();
        $this->assertSame($expected, $codes, sprintf('F3: the panel must name exactly the causes that exist (connected=%s, unreachable=%s, refused=%s, cron off=%s, blocked=%s).', var_export($this->connected, true), var_export($this->seen[0], true), var_export($this->seen[1], true), var_export($this->cron_off, true), var_export($this->blocked, true)));
        $this->assertSame($expected === [], Health_Page::says_healthy($html), 'F1: a healthy site gets one status line saying so, and a site with a problem does not.');
        foreach ($cards as $card) {
            foreach (['title', 'level', 'code', 'cause', 'fix'] as $field) {
                $this->assertNotSame('', trim($card[$field]), "F1/F8: finding {$card['code']} has a {$field}.");
            }
            $this->assertContains($card['level'], ['Problem', 'Warning'], 'F1: the level is a word, not only a colour.');
            $this->assertNotSame($card['code'], $card['title'], 'F1: the title is not the raw code.');
            $this->assertDoesNotMatchRegularExpression('/\b[1-5]\d\d\b|HTTP|_/', $card['title'], "F1: the title of {$card['code']} has no status code or code word.");
        }

        // F2, F8: every log line is a sentence with a level word and a code; the log is bounded and carries no personal data.
        $stored = (array) $this->fx->wp->get_option('hoolaha_activity_log', []);
        $this->assertLessThanOrEqual(200, count($stored), 'F7: the log keeps at most 200 entries.');
        foreach ($stored as $entry) {
            $this->assertLessThanOrEqual(400, mb_strlen($entry['message']), 'F6: a log line is short.');
            $this->assertDoesNotMatchRegularExpression('/[\w.+-]+@[\w-]+\.[\w.]+/', $entry['message'], 'F6: no email address in the log.');
            $this->assertStringNotContainsString('http', $entry['message'], 'F6: no link in the log.');
            $this->assertStringNotContainsString('BODYSECRET', $entry['message'], 'F6: no post content in the log.');
            $this->assertStringNotContainsString('Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle Longtitle', $entry['message'], 'F2: a title in the log is cut short.');
            $this->assertStringNotContainsString($this->key, $entry['message'], 'F6: no key in the log.');
            $this->assertContains($entry['level'], ['ok', 'warning', 'problem'], 'F2: every entry has a level.');
            $this->assertSame($entry['level'] === 'ok', $entry['code'] === '' || $entry['level'] === 'ok', 'F8: a problem entry carries its code.');
        }
        foreach (Health_Page::rows($html) as $row) {
            $this->assertContains($row['level'], ['OK', 'Warning', 'Problem'], 'F2: the screen shows the level as a word.');
            $this->assertMatchesRegularExpression('/^[a-z_]*$/', $row['code'], 'F8: the code is a short word.');
        }
        $this->assertStringNotContainsString('BODYSECRET', $html, 'F6: no post content on the screen.');
        $this->assertFalse(Plugin_Fixture::leaks($this->key, $html), 'F6: no key on the screen.');

        // F5: nothing on the screen uploads, emails or posts anything anywhere.
        preg_match_all('#<form\b[^>]*>#i', $html, $forms);
        foreach ($forms[0] as $form) {
            preg_match('#action="([^"]*)"#', $form, $action);
            $this->assertSame($this->fx->wp->admin_url('admin-post.php'), $action[1] ?? '', 'F5: the only form posts to this site.');
        }
        $this->assertLessThanOrEqual(1, count($forms[0]), 'F5: the only form is the one that clears the log.');
        $this->assertDoesNotMatchRegularExpression('/type="file"|mailto:|<a\b[^>]*href="https?:\/\/(?!' . preg_quote($this->host, '/') . ')/i', $html, 'F5: no upload field, mail link or link out.');
        $this->assertDoesNotMatchRegularExpression('/>\s*(send|upload|email|submit|share)[^<]*(report|log)/i', $html, 'F5: no control that sends the report.');
    }

    protected function runs(): int
    {
        return 60;
    }

    protected function maxActions(): int
    {
        return 14;
    }
}
