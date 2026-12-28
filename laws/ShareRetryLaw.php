<?php

declare(strict_types=1);

namespace Laws;

use Hoolaha\Data;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L08: failed shares back off and stop. Stories E16 (no tight loop), C4 (publishing never waits), C5 (retry).
 * Also: a button the editor shows does something, and a job that wakes up for a share that is not waiting does nothing.
 *
 * The oracle for the failure kinds is the contract: an outage, a rate limit without a code and a 5xx may succeed
 * later; a rejected key or scope, a channel that is not connected and a plan or daily quota never will.
 */
final class ShareRetryLaw extends Law
{
    /** One call and three retries (architecture: backoff 1, 5, 30 minutes, then failed). */
    private const MAX_CALLS = 4;

    /** The smallest wait before a retry, in seconds. */
    private const MIN_DELAY = 60;

    private const RETRYABLE = ['outage', 'rate_limit', 'server_500', 'server_503'];

    private const PERMANENT = ['unauthorized', 'quota', 'channel_gone'];

    private Plugin_Fixture $fx;

    private string $key;

    private string $brand;

    private int $post;

    private bool $sharing = true;

    /** Fault now active upstream, 'none' when healthy. */
    private string $fault = 'none';

    /** @var array<string, list<int>> idempotency key => seconds the plugin waited after each failed call (from the queued event) */
    private array $delays = [];

    /** @var array<string, int> idempotency key => calls when its outcome became final */
    private array $final = [];

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->connect_channel($this->brand, 'linkedin');
        $this->fx->connect($this->key, $this->brand);
        $this->fx->submit_settings(['hoolaha_share_settings' => ['platforms' => ['linkedin']]]);
        $this->fx->as_user('administrator');
        $this->post = $this->fx->create_post();
        $this->fx->publish_post($this->post);
        $this->fault = 'none';
        $this->sharing = true;
        $this->delays = [];
        $this->final = [];
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        return [
            $this->action('inject_fault', ['kind' => Gen::choice(array_merge(self::RETRYABLE, self::PERMANENT))], function (string $kind): void {
                $this->clear_fault();
                $this->inject($kind);
            }),
            $this->action('clear_fault', [], function (): void {
                $this->clear_fault();
            }),
            $this->action('wait', ['seconds' => Gen::choice([1, 30, 59, 60, 61, 299, 300, 301, 1799, 1800, 1801, 7300])], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
            $this->action('wait_random', ['seconds' => Gen::int(1, 4000)], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
            $this->action('run_cron', [], function (): void {
                $this->run_cron();
            }),
            // The longest sensible sequence in one step, so the cap is reached often.
            $this->action('wait_and_run_six_times', ['seconds' => Gen::choice([60, 300, 1801])], function (int $seconds): void {
                for ($i = 0; $i < 6; $i++) {
                    $this->fx->advance_clock($seconds);
                    $this->run_cron();
                }
            }),
            // C5: only a user who may edit and publish the post, with a good nonce, can queue a share (a copy editor edits but cannot publish).
            $this->action('click_retry_refused', ['nonce' => Gen::choice(['valid', 'valid', 'stale', 'wrong_action', 'other_user', 'garbage', 'missing']), 'role' => Gen::choice(['administrator', 'subscriber', 'contributor', 'author', 'copy_editor'])], function (string $nonce, string $role): void {
                if ($nonce === 'valid' && $role === 'administrator') {
                    return;
                }
                $before = [$this->stored(), $this->pending_events(), count($this->share_calls())];
                $this->fx->as_user($role);
                try {
                    $this->fx->admin_post('hoolaha_share_retry', ['post_id' => $this->post], $nonce);
                } finally {
                    $this->fx->as_user('administrator');
                }
                $this->assertSame($before, [$this->stored(), $this->pending_events(), count($this->share_calls())], "C5: Retry with a $nonce nonce as $role changed the share.");
            }),
            // C5: the box shows Retry or Share again exactly when pressing it queues the share; no button that does nothing.
            $this->action('button_matches_click', [], function (): void {
                $html = $this->fx->visit_screen('post', ['post' => $this->post]);
                $shown = preg_match('/<button type="submit" form="hoolaha-share-action" class="button">(Retry|Share again)<\/button>/', $html) === 1;
                $this->assertFalse($shown && ! $this->sharing, 'C5: Retry or Share again is shown although sharing is switched off for the post.');
                $before = [$this->stored(), $this->pending_events()];
                $sent = count($this->share_calls());
                $this->fx->admin_post('hoolaha_share_retry', ['post_id' => $this->post]);
                $this->assertCount(0, $this->share_calls_since($sent), 'C4: Retry must only queue the share, never call Hoolaha itself.');
                if ($shown) {
                    $this->assertSame('scheduled', $this->stored()['status'] ?? null, 'C5: the box offered a button and pressing it did not queue the share.');
                    $this->assertCount(1, $this->pending_events(), 'C5: pressing the button must queue one job.');
                } else {
                    $this->assertSame($before, [$this->stored(), $this->pending_events()], 'C5: with no button shown, the retry request must change nothing.');
                }
            }),
            // Sharing is switched off in the box while a retry is queued: the job must not send (C3, C5).
            $this->action('set_sharing', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->editor_save($this->post, $on ? ['hoolaha_share_enabled' => '1'] : []);
                $this->sharing = $on;
            }),
            // Something wakes the job for a share that already has its outcome: nothing may be sent (C2, E16).
            $this->action('stray_event', [], function (): void {
                $before = [$this->stored(), count($this->share_calls())];
                $this->fx->wp->wp_schedule_single_event($this->fx->wp->now, Data::CRON_SHARE, [$this->post]);
                $this->fx->run_due_cron();
                $this->assertSame($before, [$this->stored(), count($this->share_calls())], 'E16: a job for a share that is not waiting must send nothing and change nothing.');
            })->when(fn (): bool => in_array($this->stored()['status'] ?? '', ['posted', 'partial', 'failed', 'queued'], true)),
            $this->action('click_retry', [], function (): void {
                $sent = count($this->share_calls());
                $before = $this->stored();
                $queued = $this->pending_events();
                $result = $this->fx->admin_post('hoolaha_share_retry', ['post_id' => $this->post]);
                // A share that is still waiting for its own retry must not be sent again early: that skips the backoff.
                if ($before !== null && in_array($before['status'], ['scheduled', 'retrying'], true) && $this->fx->wp->now - $before['updated_at'] <= 7200) {
                    $this->assertSame($queued, $this->pending_events(), 'E16: Retry on a share that is still waiting queued another job, which skips the backoff.');
                }
                $this->assertTrue($result->completed(), 'C5: Retry by an administrator with a valid nonce must go back to the editor.');
                $this->assertCount(0, $this->share_calls_since($sent), 'C4: Retry must only queue the share, never call Hoolaha itself.');
            }),
        ];
    }

    protected function check(): void
    {
        $by_key = [];
        foreach ($this->share_calls() as $call) {
            $by_key[(string) $call->header('Idempotency-Key')][] = $call;
        }
        foreach ($by_key as $key => $calls) {
            $this->assertLessThanOrEqual(self::MAX_CALLS, count($calls), "E16: share $key was sent " . count($calls) . ' times, the cap is ' . self::MAX_CALLS . '.');
            for ($i = 1; $i < count($calls); $i++) {
                $gap = $calls[$i]->at - $calls[$i - 1]->at;
                $this->assertGreaterThanOrEqual(self::MIN_DELAY, $gap, "E16: share $key was sent again after $gap s, the minimum wait is " . self::MIN_DELAY . ' s (tight retry loop).');
                $planned = $this->delays[$key][$i - 1] ?? self::MIN_DELAY;
                $this->assertGreaterThanOrEqual($planned, $gap, "E16: share $key was retried after $gap s but the plugin queued the retry $planned s ahead.");
            }
            if (isset($this->final[$key])) {
                $this->assertCount($this->final[$key], $calls, "E16: share $key had a final outcome after {$this->final[$key]} calls and was sent again.");
            }
            $delays = $this->delays[$key] ?? [];
            for ($i = 1; $i < count($delays); $i++) {
                $this->assertGreaterThanOrEqual($delays[$i - 1], $delays[$i], "E16: the wait before retry " . ($i + 1) . " of share $key ({$delays[$i]} s) is shorter than the wait before retry $i ({$delays[$i - 1]} s).");
            }
        }

        $result = $this->stored();
        if ($result === null) {
            return;
        }
        $pending = $this->pending_events();
        if (in_array($result['status'], ['posted', 'partial', 'queued', 'failed'], true)) {
            $this->assertSame([], $pending, "E16: the share is {$result['status']} but a job is still queued for it.");
        }
        if ($result['status'] === 'retrying') {
            $this->assertCount(1, $pending, 'E16: a retrying share must have exactly one queued job.');
            $this->assertGreaterThanOrEqual($result['updated_at'] + self::MIN_DELAY, $pending[0], 'E16: the queued retry is less than the minimum wait away.');
        }
    }

    private function run_cron(): void
    {
        $calls_before = count($this->share_calls());
        $this->fx->run_due_cron();
        $new = $this->share_calls_since($calls_before);
        $this->assertLessThanOrEqual(1, count($new), 'E16: one cron run sent the same post to Hoolaha ' . count($new) . ' times (tight loop).');
        if ($new === []) {
            return;
        }
        $key = (string) $new[0]->header('Idempotency-Key');
        $calls = count(array_filter($this->share_calls(), static fn ($c): bool => $c->header('Idempotency-Key') === $key));
        $result = $this->stored();
        $this->assertNotNull($result, 'C5: a share that was sent must have a stored result.');
        $pending = $this->pending_events();

        if (in_array($this->fault, self::RETRYABLE, true)) {
            if ($calls < self::MAX_CALLS) {
                $this->assertSame('retrying', $result['status'], "E16: call $calls failed with {$this->fault}, which is temporary, so the share must be retried.");
                $this->assertCount(1, $pending, 'E16: a retry must be queued after a temporary failure.');
                $this->delays[$key][] = $pending[0] - $this->fx->wp->now;
                $this->assertGreaterThanOrEqual(self::MIN_DELAY, $pending[0] - $this->fx->wp->now, 'E16: the retry is queued for sooner than the minimum wait.');
            } else {
                $this->assertSame('failed', $result['status'], 'E16: after the last allowed call the share must be marked failed.');
                $this->assertSame([], $pending, 'E16: no retry may be queued after the cap.');
                $this->final[$key] = $calls;
            }
        } elseif (in_array($this->fault, self::PERMANENT, true)) {
            $this->assertSame('failed', $result['status'], "E16: {$this->fault} cannot succeed later, so the share must fail at once and not be retried.");
            $this->assertSame([], $pending, "E16: a job is queued after the permanent failure {$this->fault}.");
            $this->final[$key] = $calls;
        } else {
            $this->assertNotContains($result['status'], ['scheduled', 'retrying'], 'C5: a healthy call must leave a result, not a waiting state.');
            $this->assertSame([], $pending, 'E16: a healthy call must not queue another job.');
            $this->final[$key] = $calls;
        }
    }

    private function inject(string $kind): void
    {
        $h = $this->fx->hoolaha;
        match ($kind) {
            'outage' => $h->outage = true,
            'rate_limit' => $h->rate_limit_next = 100000,
            'server_500' => $h->force_status = 500,
            'server_503' => $h->force_status = 503,
            'unauthorized' => $h->revoke_key($this->key),
            'quota' => $h->publish_quota_exceeded = true,
            'channel_gone' => $h->disconnect_channel($this->brand, 'linkedin'),
        };
        $this->fault = $kind;
    }

    private function clear_fault(): void
    {
        $h = $this->fx->hoolaha;
        $h->outage = false;
        $h->rate_limit_next = 0;
        $h->force_status = null;
        $h->publish_quota_exceeded = false;
        if ($this->fault === 'unauthorized') {
            $h->restore_key($this->key);
        }
        if ($this->fault === 'channel_gone') {
            $h->connect_channel($this->brand, 'linkedin');
        }
        $this->fault = 'none';
    }

    /** @return list<\Laws\Support\Http_Request> */
    private function share_calls(): array
    {
        return $this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts');
    }

    /** @return list<\Laws\Support\Http_Request> */
    private function share_calls_since(int $count): array
    {
        return array_slice($this->share_calls(), $count);
    }

    /** @return list<int> timestamps of the queued share jobs of the post */
    private function pending_events(): array
    {
        $out = [];
        foreach ($this->fx->wp->cron_events() as $e) {
            if ($e['hook'] === Data::CRON_SHARE && $e['args'] === [$this->post]) {
                $out[] = $e['timestamp'];
            }
        }
        sort($out);
        return $out;
    }

    /** @return array{status: string, updated_at: int, attempts: int}|null */
    private function stored(): ?array
    {
        $raw = $this->fx->wp->get_post_meta($this->post, Data::META_SHARE_RESULT, true);
        return is_array($raw) ? $raw : null;
    }

    protected function runs(): int
    {
        return 400;
    }

    protected function maxActions(): int
    {
        return 20;
    }
}
