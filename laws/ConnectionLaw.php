<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Fake_Hoolaha;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L01: connecting, rotating and disconnecting the API key, the constant, the brand ID and the status.
 *
 * Stories: A2 (paste key, scope hint), A3 (status), A4 (disconnect, constant), A5 (revoked key, reconnect),
 * A6 (brand ID), D1 (disclosure before key field, nothing sent before connecting), E1 (key storage and leaks),
 * E8 (no call without a key), E10 (no key in messages), E14 (rotation).
 */
final class ConnectionLaw extends Law
{
    private Plugin_Fixture $fx;

    /** The key as the plugin should have stored it ('' = none). */
    private string $stored = '';

    private bool $const_on = false;

    private string $brand = '';

    /** Every key string the law ever typed or issued, to scan for leftovers. @var list<string> */
    private array $all_keys = [];

    private int $bad_counter = 0;

    /** True after a disconnect that removed the key, until a key may be probed again. */
    private bool $cleared = false;

    /** True while the cached status may be older than upstream. */
    private bool $stale = false;

    /** Requests already compared with the effective key. */
    private int $verified = 0;

    /** Request count at the moment the site became keyless; null while keyed. */
    private ?int $keyless_mark = 0;

    /** Brand IDs that have articles upstream. @var list<string> */
    private array $brands = [];

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->all_keys = [Fake_Hoolaha::CONSTANT_KEY];
        $this->fx->as_user('administrator');
        $brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->add_article($brand, 'one');
        $this->brands = [$brand];
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    private function effective(): string
    {
        return $this->const_on ? Fake_Hoolaha::CONSTANT_KEY : $this->stored;
    }

    /** A key upstream knows (the fake would invent a half-made record for an unknown one). */
    private function target(): string
    {
        return isset($this->fx->hoolaha->keys[$this->effective()]) ? $this->effective() : Fake_Hoolaha::CONSTANT_KEY;
    }

    private function new_valid_key(): string
    {
        $key = $this->fx->hoolaha->issue_key();
        $this->all_keys[] = $key;
        return $key;
    }

    /** What upstream says about the effective key right now. @return array{state: string, articles: string, share: string} */
    private function expected_status(): array
    {
        if ($this->fx->hoolaha->outage) {
            return ['state' => 'unreachable', 'articles' => 'unknown', 'share' => 'unknown'];
        }
        $record = $this->fx->hoolaha->keys[$this->effective()] ?? null;
        $valid = $record !== null && ! $record['revoked'];
        $articles = $valid && in_array('articlefactory', $record['scopes'], true) ? 'ok' : 'denied';
        $share = $valid && in_array('publish', $record['scopes'], true) ? 'ok' : 'denied';
        $state = $articles === 'ok' || $share === 'ok' ? 'connected' : 'unauthorized';
        return ['state' => $state, 'articles' => $articles, 'share' => $share];
    }

    /** A save of the settings form that changes only what is given. */
    private function save(array $changes): void
    {
        $this->fx->as_user('administrator');
        $result = $this->fx->submit_settings($changes);
        $this->assertTrue($result->completed(), 'An administrator with a valid nonce saves the settings form (A2).');
        $this->assert_no_leak($result->output . (string) $result->redirect, 'the settings save response');
    }

    private function assert_no_leak(string $text, string $where): void
    {
        foreach ($this->all_keys as $key) {
            $this->assertFalse(Plugin_Fixture::leaks($key, $text), "E1/E10: an API key must never appear in {$where}.");
        }
    }

    private function probed(): void
    {
        $this->stale = false;
    }

    protected function actions(): array
    {
        $typed = ['plain', 'padded'];
        return [
            $this->action('save_new_key', ['style' => Gen::choice($typed)], function (string $style): void {
                $key = $this->new_valid_key();
                $this->save(['hoolaha_api_key' => $style === 'padded' ? "  {$key}\t " : $key]);
                if (! $this->const_on) {
                    $this->stored = $key; // Surrounding whitespace is trimmed (A2).
                    $this->probed();
                }
                $this->keyless_mark = null;
                $this->cleared = false;
            }),
            $this->action('save_invalid_key', [], function (): void {
                $key = sprintf('bad_key_%04d_x', ++$this->bad_counter);
                $this->all_keys[] = $key;
                $this->save(['hoolaha_api_key' => $key]);
                if (! $this->const_on) {
                    $this->stored = $key;
                    $this->probed();
                }
                $this->keyless_mark = null;
                $this->cleared = false;
            }),
            $this->action('save_key_with_line_break', [], function (): void {
                // A pasted key must never be able to add a header line.
                $this->fx->as_user('administrator');
                $this->fx->submit_settings(['hoolaha_api_key' => sprintf("bad_cr_%04d\r\nX-Evil: 1", $this->bad_counter)]);
                ++$this->bad_counter;
                $stored = (string) $this->fx->wp->get_option('hoolaha_api_key');
                $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $stored, 'E1: a stored key must not hold line breaks that could inject a header.');
                if (! $this->const_on) {
                    $this->all_keys[] = $stored;
                    $this->stored = $stored;
                    $this->probed();
                }
                $this->keyless_mark = null;
                $this->cleared = false;
            }),
            $this->action('save_empty_key', [], function (): void {
                $this->save(['hoolaha_api_key' => '']);
            }),
            $this->action('save_same_key_again', [], function (): void {
                $this->save(['hoolaha_api_key' => $this->stored]);
            })->when(fn (): bool => $this->stored !== ''),
            $this->action('toggle_constant', [], function (): void {
                $this->const_on = ! $this->const_on;
                $this->fx->define_key_constant($this->const_on);
                $this->stale = true;
                $this->keyless_mark = null;
                $this->cleared = false;
            }),
            $this->action('set_brand', ['kind' => Gen::choice(['known', 'unknown', 'upper', 'malformed', 'empty'])], function (string $kind): void {
                $before = $this->brand;
                $malformed = ['abc', '123e4567', 'x<script>alert(1)</script>y', 'g23e4567-e89b-12d3-a456-426614174000', '123e4567-e89b-12d3-a456-4266141740001', "x\ny", '../../etc'];
                $value = match ($kind) {
                    'known' => $this->brands[0],
                    'unknown' => sprintf('%08x-2222-4222-8222-%012x', 0xAA000000 + $this->bad_counter++, 7),
                    'upper' => strtoupper($this->brands[0]),
                    'empty' => '',
                    default => $malformed[$this->bad_counter++ % count($malformed)],
                };
                $requests = count($this->fx->hoolaha->requests);
                $keyed = $this->effective() !== '';
                $this->save(['hoolaha_brand_id' => $value]);
                if ($kind === 'malformed') {
                    $this->assertSame($before, (string) $this->fx->wp->get_option('hoolaha_brand_id'), 'A6: a malformed brand ID must be refused and the previous value kept. Sent: ' . json_encode($value));
                    $this->assertCount($requests, $this->fx->hoolaha->requests, 'A6: a malformed brand ID must not cause any request.');
                    return;
                }
                $this->brand = strtolower($value);
                if ($kind !== 'empty' && $keyed) {
                    $listed = array_filter(
                        array_slice($this->fx->hoolaha->requests, $requests),
                        fn ($r): bool => str_contains($r->path, '/brands/' . $this->brand . '/index.json')
                    );
                    $this->assertNotEmpty($listed, 'A6: the plugin must check a new brand ID with Hoolaha right away when a key exists.');
                }
            }),
            $this->action('disconnect', [], function (): void {
                $requests = count($this->fx->hoolaha->requests);
                $this->fx->as_user('administrator');
                $result = $this->fx->admin_post('hoolaha_disconnect');
                $this->assertTrue($result->completed(), 'A4: an administrator with a valid nonce can press Disconnect.');
                $this->assertCount($requests, $this->fx->hoolaha->requests, 'E8: disconnecting must not call Hoolaha.');
                if (! $this->const_on) {
                    $this->stored = '';
                    $this->cleared = true;
                    $this->keyless_mark = count($this->fx->hoolaha->requests);
                } // With the constant, the plugin cannot remove the key and says so.
            }),
            $this->action('revoke_upstream', [], function (): void {
                $this->fx->hoolaha->revoke_key($this->target());
                $this->stale = true;
            }),
            $this->action('restore_upstream', [], function (): void {
                $this->fx->hoolaha->restore_key($this->target());
                $this->stale = true;
            }),
            $this->action('change_scopes', ['scopes' => Gen::choice([[], ['articlefactory'], ['publish'], ['articlefactory', 'publish']])], function (array $scopes): void {
                $this->fx->hoolaha->set_scopes($this->target(), $scopes);
                $this->stale = true;
            }),
            $this->action('outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
                $this->stale = true;
            }),
            $this->action('check_again', [], function (): void {
                $this->fx->as_user('administrator');
                $result = $this->fx->admin_post('hoolaha_check_connection');
                $this->assertTrue($result->completed(), 'A3: Check again by an administrator with a valid nonce ends in a redirect.');
                $this->probed();
            })->when(fn (): bool => $this->effective() !== ''),
            $this->action('check_during_blip', ['kind' => Gen::choice(['rate_limit', 'server_error'])], function (string $kind): void {
                // Both probes fail transiently: the key must not be called invalid (A3, A5).
                $kind === 'rate_limit' ? $this->fx->hoolaha->rate_limit_next = 2 : $this->fx->hoolaha->fail_next(500, '', 2);
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_check_connection');
                $state = $this->fx->snapshot()['options']['hoolaha_connection']['state'] ?? null;
                $this->assertSame('unreachable', $state, 'A3/A5: a temporary failure at Hoolaha is "unreachable", never "invalid key".');
                $this->stale = true;
            })->when(fn (): bool => $this->effective() !== '' && ! $this->fx->hoolaha->outage),
            $this->action('open_settings', [], function (): void {
                $checked = (int) (($this->fx->snapshot()['options']['hoolaha_connection']['checked_at'] ?? 0));
                $page = $this->fx->visit_screen('hoolaha');
                $keyed = $this->effective() !== '';
                $this->assert_no_leak($page, 'the settings page (E1)');
                // Opening the page re-checks a status older than five minutes.
                if ($keyed && $this->fx->wp->now - $checked > 300) {
                    $this->probed();
                }
                $this->assert_page($page, $keyed);
            }),
            $this->action('open_other_screens', [], function (): void {
                foreach (['plugins', 'dashboard', 'edit-post', 'hoolaha-articles'] as $screen) {
                    $this->assert_no_leak($this->fx->visit_screen($screen), "the {$screen} screen (E1)");
                }
                $front = $this->fx->front_request();
                $this->assert_no_leak($front['output'] . $front['content'], 'a front-end page (E1)');
                $this->fx->run_due_cron();
            }),
            $this->action('wait', ['seconds' => Gen::int(1, 7200)], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
        ];
    }

    private function assert_page(string $page, bool $keyed): void
    {
        $locked = $this->const_on;
        if (! $locked) {
            $this->assertStringContainsString('name="hoolaha_api_key"', $page, 'A5/E14: the key field is always there to paste or replace a key.');
            $this->assertStringContainsString('value=""', $page, 'E1: the key field is printed empty.');
            $this->assertStringContainsString('articlefactory', $page, 'A2: the screen names the scope to give the key.');
            $this->assertStringContainsString('publish', $page, 'A2: the screen names the publish scope.');
            $this->assertStringContainsString(\Hoolaha\Urls::api_keys(), $page, 'A2: the screen links to where a key is made.');
            $disclosure = strpos($page, 'What is sent to Hoolaha');
            $this->assertNotFalse($disclosure, 'D1: the data disclosure is on the screen.');
            $this->assertLessThan(strpos($page, 'name="hoolaha_api_key"'), $disclosure, 'D1: the disclosure comes before the key field.');
        } else {
            $this->assertStringContainsString('HOOLAHA_API_KEY', $page, 'A4: a key from wp-config.php is announced as such.');
            $this->assertStringNotContainsString('name="hoolaha_api_key"', $page, 'A4/E1: no key field when the constant holds the key.');
        }
        $this->assertStringContainsString(\Hoolaha\Urls::terms(), $page, 'D1: the terms are linked.');
        $this->assertStringContainsString(\Hoolaha\Urls::privacy(), $page, 'D1: the privacy policy is linked.');
        $this->assertStringContainsString('name="hoolaha_brand_id"', $page, 'A6: the brand ID field exists.');
        $this->assertStringContainsString(\Hoolaha\Urls::article_factory($this->brand), $page, 'A6: the screen links to where the brand ID is shown.');

        if (! $keyed) {
            $this->assertStringNotContainsString('hoolaha_check_connection', $page, 'A3: no status controls without a key.');
            return;
        }
        if ($this->stale) {
            return;
        }
        $expected = $this->expected_status();
        $label = ['connected' => 'Connected', 'unauthorized' => 'Invalid or revoked key', 'unreachable' => 'Hoolaha could not be reached'][$expected['state']];
        $this->assertStringContainsString("<strong>{$label}</strong>", $page, "A3: the status must read \"{$label}\" because upstream says {$expected['state']}.");
        if ($expected['state'] === 'connected' && ($expected['articles'] === 'denied' || $expected['share'] === 'denied')) {
            $this->assertStringContainsString('The key may lack the scope', $page, 'A2/A3: a missing scope is told to the admin.');
        }
        if ($expected['state'] === 'unauthorized') {
            // A5: the way back, and the rest of the site keeps working.
            $this->assertStringContainsString('Reconnect', $this->fx->visit_screen('edit-post'), 'A5: a revoked key gets a notice with a reconnect link.');
            $front = $this->fx->front_request();
            $this->assertStringNotContainsString('hoolaha', strtolower($front['output']), 'A5: a revoked key changes nothing on the front end.');
        }
    }

    protected function check(): void
    {
        $effective = $this->effective();
        $options = $this->fx->wp->blog->options;

        // The stored key is exactly what the admin saved, empty after disconnect, and it is not autoloaded (E1, A4, E14).
        $this->assertSame($this->stored, (string) $this->fx->wp->get_option('hoolaha_api_key'), 'E1/A4/E14: the stored key must be exactly the last one saved, and empty after disconnect.');
        $this->assertNotContains('hoolaha_api_key', $this->fx->wp->autoloaded_options(), 'E1: the key must not be an autoloaded option.');
        $this->assertSame($this->brand, (string) $this->fx->wp->get_option('hoolaha_brand_id'), 'A6: the brand ID is stored only when well-formed (lower case), and survives disconnect.');

        // A key lives in its own option and nowhere else; old and constant keys live nowhere (E1, E14, A4).
        $log = $this->fx->wp->log_text();
        $health = (string) json_encode($this->fx->site_health_info());
        foreach ($this->all_keys as $key) {
            foreach ($options as $name => $row) {
                $holds = str_contains((string) json_encode($row['value'] ?? $row), $key);
                $allowed = $name === 'hoolaha_api_key' && $key === $this->stored;
                $this->assertTrue($allowed || ! $holds, "E1/E14/A4: key {$key} must not be kept in option {$name} (old keys are removed at once, the constant is never copied).");
            }
            $this->assertFalse(Plugin_Fixture::leaks($key, $log), 'E1/E10: no key in the log.');
            $this->assertFalse(Plugin_Fixture::leaks($key, $health), 'E1: no key in Site Health data.');
        }
        $this->assertStringNotContainsString(Fake_Hoolaha::CONSTANT_KEY, (string) json_encode($this->fx->wp->blog->meta), 'A4: the constant key is never copied into post meta.');

        // E8: nothing is sent while there is no key; every request carries exactly the key in force (E14).
        $requests = $this->fx->hoolaha->requests;
        if ($effective === '') {
            $this->keyless_mark ??= count($requests);
            $this->assertCount($this->keyless_mark, $requests, 'E8: no request may be sent before a key exists or after disconnect.');
            $this->assertCount($this->keyless_mark, $this->fx->traffic(), $this->keyless_mark === 0 ? 'E8/D1: nothing leaves the site before a key is saved.' : 'E8: nothing leaves the site after disconnect.');
        }
        foreach (array_slice($requests, $this->verified) as $request) {
            $this->assertSame('Bearer ' . $effective, $request->header('Authorization'), 'E14/A4: every request carries the key in force: the constant when set, else the newest saved key.');
        }
        $this->verified = count($requests);
        foreach ($this->fx->traffic() as $traffic) {
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $traffic->header('Authorization') ?? '', 'E1: no header injection through the key.');
        }

        // Status follows upstream after a check (A3, A5).
        $connection = $this->fx->snapshot()['options']['hoolaha_connection'] ?? null;
        if ($effective === '' && $this->cleared) {
            $this->assertNull($connection, 'A4: Disconnect must also forget the cached connection state.');
        } elseif ($effective !== '' && ! $this->stale) {
            $this->assertSame($this->expected_status(), array_intersect_key((array) $connection, array_flip(['state', 'articles', 'share'])), 'A3/A5: after a check the stored status must match what Hoolaha says about the key and its scopes.');
        }
    }

    protected function runs(): int
    {
        return 120;
    }

    protected function maxActions(): int
    {
        return 12;
    }
}
