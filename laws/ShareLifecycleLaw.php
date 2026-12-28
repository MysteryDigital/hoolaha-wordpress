<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L07: what happens to a post from draft to published, across edits, status changes, faults and retries.
 * Stories C2, C3, C4, C5, C6, C7, C13 (the result record), E7. The site rules (post types, categories, approval, share
 * time) have their own model in ShareSelectionLaw; here every post is a plain post with the default settings.
 */
final class ShareLifecycleLaw extends Law
{
    private const BODY_MARKER = 'SECRETBODY';

    /** Titles and what the plugin must send for them (tags stripped, entities decoded). */
    private const TITLES = [['Plain title', 'Plain title'], ['Bold <b>move</b>', 'Bold move'], ['Fish &amp; chips', 'Fish & chips']];

    private const EXCERPTS = ['An excerpt.', ''];

    private Plugin_Fixture $fx;

    private string $key;

    private string $brand;

    /**
     * @var array<int, array{type: string, enabled: bool, platforms: list<string>, title: int, excerpt: int, credits: int, again: int, dirty: bool}>
     */
    private array $posts = [];

    /** @var array<int, array<string, string>> post => platform => platform post id, as first shown as posted */
    private array $seen_posted = [];

    /** True after a revoked key fault: the stored connection state may stay "invalid" for good. */
    private bool $broken = false;

    /** @var array<int, true> posts that were pending while a fault was injected */
    private array $tainted = [];

    private bool $disconnected = false;

    /** True while the key lacks the publish scope and the plugin knows it: jobs queued earlier must send nothing. */
    private bool $no_scope = false;

    private int $seen_requests = 0;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->connect_channel($this->brand, 'linkedin');
        $this->fx->hoolaha->connect_channel($this->brand, 'bluesky');
        $this->fx->connect($this->key, $this->brand);
        $this->fx->submit_settings(['hoolaha_share_settings' => ['platforms' => ['linkedin', 'bluesky']]]);
        $this->fx->as_user('administrator');
        $this->seen_requests = count($this->fx->hoolaha->requests);
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        $has_posts = fn (): bool => $this->posts !== [];
        $platforms = Gen::choice([[], ['linkedin'], ['bluesky'], ['linkedin', 'bluesky']]);

        return [
            $this->action('create_draft', ['type' => Gen::choice(['post', 'wp_block']), 'title' => Gen::int(0, 2), 'excerpt' => Gen::int(0, 1)], function (string $type, int $title, int $excerpt): void {
                $this->quiet(function () use ($type, $title, $excerpt): void {
                    $id = $this->fx->create_post([
                        'post_type' => $type,
                        'post_title' => self::TITLES[$title][0],
                        'post_excerpt' => self::EXCERPTS[$excerpt],
                        // Longer than WordPress's own automatic excerpt (55 words), so a leak of the body shows.
                        'post_content' => str_repeat('filler ', 80) . self::BODY_MARKER,
                    ]);
                    $this->posts[$id] = ['type' => $type, 'enabled' => true, 'platforms' => [], 'title' => $title, 'excerpt' => $excerpt, 'credits' => 0, 'again' => 0, 'dirty' => false];
                });
            })->when(fn (): bool => count($this->posts) < 5),

            $this->action('publish_in_editor', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $this->publishing($id, fn () => $this->fx->editor_save($id, $this->form($id) + ['post_status' => 'publish']));
            })->when($has_posts),

            $this->action('publish_via_api', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $this->publishing($id, fn () => $this->fx->publish_post($id));
            })->when($has_posts),

            $this->action('edit_published', ['post' => Gen::int(0, 99), 'title' => Gen::int(0, 2)], function (int $n, int $title): void {
                $id = $this->post_id($n);
                $this->posts[$id]['title'] = $title;
                $this->saved_queues_nothing($id, ['post_title' => self::TITLES[$title][0]]);
            })->when($has_posts),

            $this->action('unpublish', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $this->posts[$id]['dirty'] = true;
                $this->quiet(fn () => $this->fx->set_post_status($id, 'draft'));
            })->when($has_posts),

            $this->action('set_private', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $this->posts[$id]['dirty'] = true;
                $this->quiet(fn () => $this->fx->set_post_status($id, 'private'));
            })->when($has_posts),

            $this->action('set_password', ['post' => Gen::int(0, 99), 'on' => Gen::bool()], function (int $n, bool $on): void {
                $id = $this->post_id($n);
                $this->posts[$id]['dirty'] = true;
                $this->quiet(fn () => $this->fx->update_post($id, ['post_password' => $on ? 'secret' : '']));
            })->when($has_posts),

            $this->action('schedule', ['post' => Gen::int(0, 99), 'ahead' => Gen::int(120, 7200)], function (int $n, int $ahead): void {
                $id = $this->post_id($n);
                $this->quiet(fn () => $this->fx->schedule_post($id, $ahead));
            })->when($has_posts),

            $this->action('trash', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $this->posts[$id]['dirty'] = true;
                $this->quiet(fn () => $this->fx->trash_post($id));
            })->when($has_posts),

            $this->action('untrash', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $this->quiet(fn () => $this->fx->untrash_post($id));
            })->when($has_posts),

            $this->action('set_share_choice', ['post' => Gen::int(0, 99), 'enabled' => Gen::bool(), 'platforms' => $platforms], function (int $n, bool $enabled, array $chosen): void {
                $id = $this->post_id($n);
                $this->posts[$id]['dirty'] = true;
                $this->posts[$id]['enabled'] = $enabled;
                $this->posts[$id]['platforms'] = $chosen;
                $this->saved_queues_nothing($id, []);
            })->when($has_posts),

            $this->action('wait', ['seconds' => Gen::int(1, 4000)], function (int $seconds): void {
                $this->quiet(fn () => $this->fx->advance_clock($seconds));
            }),

            $this->action('run_cron', ['fault' => Gen::choice(['none', 'none', 'none', 'outage', 'rate_limit', 'server_error', 'quota', 'revoked'])], function (string $fault): void {
                $this->run_cron($fault);
            }),

            // A channel failing on its own (C5): the post is partly shared and a retry must resend only that channel.
            $this->action('bluesky_outcome', ['fails' => Gen::bool()], function (bool $fails): void {
                if ($fails) {
                    $this->fx->hoolaha->outcomes['bluesky'] = ['status' => 'failed', 'errorCode' => 'rate_limited', 'retryable' => true];
                } else {
                    unset($this->fx->hoolaha->outcomes['bluesky']);
                }
            }),

            // C4/E5: after a disconnect nothing may reach Hoolaha, even from jobs queued before it.
            $this->action('disconnect', [], function (): void {
                $this->fx->admin_post('hoolaha_disconnect');
                $this->disconnected = true;
                $this->broken = true;
            })->when(fn (): bool => ! $this->disconnected),

            // C4: the key loses the publish scope while a share waits in the queue. Once the plugin has seen it
            // (connection check), the due job must not call Hoolaha, not even to be refused.
            $this->action('drop_publish_scope', [], function (): void {
                $this->fx->hoolaha->set_scopes($this->key, ['articlefactory']);
                $this->fx->admin_post('hoolaha_check_connection');
                $this->no_scope = true;
                $this->broken = true;
                $calls = $this->publish_route_calls();
                $before = [];
                foreach (array_keys($this->posts) as $id) {
                    $before[$id] = $this->stored($id);
                }
                $this->fx->advance_clock(31 * 60);
                $this->fx->run_due_cron();
                foreach ($before as $id => $old) {
                    $now = $this->stored($id);
                    if ($old === null || $now === null || ! in_array($old['status'], ['scheduled', 'retrying'], true)) {
                        continue;
                    }
                    // Nothing was tried, so no channel outcome may be invented (a "channel gone" claim would be false).
                    $this->assertSame('failed', $now['status'], "C4: post $id waited for a share and the key lost the publish scope: it must end failed, not " . $now['status'] . '.');
                    $this->assertSame($old['channels'], $now['channels'], "C4: post $id was not sent, so its channel outcomes must not change.");
                }
                $this->assertSame($calls, $this->publish_route_calls(), 'C4: the plugin called the publish routes although it knows the key has no publish scope.');
            })->when(fn (): bool => ! $this->disconnected && ! $this->no_scope && array_filter(array_keys($this->posts), fn (int $id): bool => in_array($this->stored($id)['status'] ?? '', ['scheduled', 'retrying'], true)) !== []),

            $this->action('restore_publish_scope', [], function (): void {
                $this->fx->hoolaha->set_scopes($this->key, ['articlefactory', 'publish']);
                $this->fx->admin_post('hoolaha_check_connection');
                $this->no_scope = false;
            })->when(fn (): bool => ! $this->disconnected && $this->no_scope),

            // C2/C5: a duplicate or lost cron event for a post whose share is already settled does nothing.
            $this->action('stray_job', ['post' => Gen::int(0, 99)], function (int $n): void {
                $settled = array_values(array_filter(array_keys($this->posts), fn (int $id): bool => in_array($this->stored($id)['status'] ?? '', ['posted', 'failed', 'partial'], true)));
                $id = $settled[$n % count($settled)];
                $before = $this->stored($id);
                $sent = fn (): int => count(array_filter($this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts'), static fn ($r): bool => str_starts_with((string) $r->header('Idempotency-Key'), $id . ':')));
                $calls = $sent();
                $this->fx->request('cron', fn () => $this->fx->wp->wp_schedule_single_event($this->fx->wp->now, \Hoolaha\Data::CRON_SHARE, [$id]));
                $this->fx->run_due_cron();
                $this->assertSame($before, $this->stored($id), "C2/C5: a stray share event changed the settled result of post $id.");
                $this->assertSame($calls, $sent(), "C2/C5: a stray share event for the settled post $id called Hoolaha.");
            })->when(fn (): bool => array_filter(array_keys($this->posts), fn (int $id): bool => in_array($this->stored($id)['status'] ?? '', ['posted', 'failed', 'partial'], true)) !== []),

            $this->action('settle', [], function (): void {
                $this->settle();
            }),

            $this->action('click_retry', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $this->posts[$id]['dirty'] = true;
                $before = $this->stored($id);
                $offered = $before !== null && (in_array($before['status'], ['failed', 'partial', 'posted'], true)
                    || (in_array($before['status'], ['scheduled', 'retrying'], true) && $this->fx->wp->now - $before['updated_at'] > 7200));
                $result = $this->fx->admin_post('hoolaha_share_retry', ['post_id' => $id]);
                $this->assertTrue($result->completed(), 'C5: an administrator retrying with a valid nonce must be sent back to the editor.');
                if ($offered && $this->live($id) && $this->posts[$id]['enabled']) {
                    $this->posts[$id]['credits']++;
                    if ($before['status'] === 'posted' || ! in_array($before['status'], ['failed', 'partial'], true)) {
                        $this->posts[$id]['again']++; // A new share of everything is a new share the user asked for.
                        $this->seen_posted[$id] = [];
                    }
                }
            })->when($has_posts),
        ];
    }

    protected function check(): void
    {
        $this->assertNoPublishCallFromRequests();
        $requests = $this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts');
        foreach ($requests as $request) {
            $body = $request->json();
            $this->assertIsArray($body, 'E7: a share request must carry a JSON object.');
            $this->assertSame([], array_diff(array_keys($body), ['brandId', 'text', 'platforms', 'language']), 'E7: only the brand, the text, the channels and the language may leave the site.');
            $this->assertStringNotContainsString(self::BODY_MARKER, (string) $request->body, 'E7: the post body must never be sent.');
            $this->assertStringNotContainsString('secret', (string) $request->body, 'E7: a post password must never be sent.');
            $this->assertMatchesRegularExpression('/^\d+:\d+$/', (string) $request->header('Idempotency-Key'), 'C2: the idempotency key is the post ID and the share revision.');
        }

        $by_post = [];
        foreach ($this->fx->hoolaha->posts as $created) {
            [$id] = explode(':', (string) $created['key']);
            $by_post[(int) $id][] = $created;
        }
        foreach ($by_post as $id => $created) {
            $model = $this->posts[$id] ?? null;
            $this->assertNotNull($model, 'C7: Hoolaha received a share for a post this test never made.');
            $this->assertLessThanOrEqual(1 + $model['credits'], count($created), "C2/C6: post $id was submitted " . count($created) . ' times but the user asked for ' . (1 + $model['credits']) . ': editing, status changes and retries must not re-share.');
            $posted = [];
            foreach ($created as $c) {
                foreach ($c['channels'] as $channel) {
                    if (($channel['status'] ?? '') === 'posted') {
                        $posted[$channel['platform']] = ($posted[$channel['platform']] ?? 0) + 1;
                    }
                }
            }
            foreach ($posted as $platform => $times) {
                $this->assertLessThanOrEqual(1 + $model['again'], $times, "C5: post $id reached $platform $times times: a retry must send only failed channels.");
            }
        }

        foreach (array_keys($this->posts) as $id) {
            $all = $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_RESULT, false);
            $this->assertLessThanOrEqual(1, count($all), "C13: post $id must have one share record, not " . count($all) . '.');
            $result = $this->stored($id);
            if ($result === null) {
                continue;
            }
            $platforms = array_column($result['channels'], 'platform');
            $this->assertSame(array_values(array_unique($platforms)), $platforms, "C5: the result of post $id lists a channel twice.");
            foreach ($result['channels'] as $channel) {
                $this->assertArrayNotHasKey('error_message', $channel, 'E10: the upstream error text must not be stored.');
            }
            foreach ($this->seen_posted[$id] ?? [] as $platform => $remote) {
                $now = array_values(array_filter($result['channels'], static fn (array $c): bool => $c['platform'] === $platform));
                $this->assertNotSame([], $now, "C5: $platform was posted for post $id and a later call erased it from the result.");
                $this->assertSame('posted', $now[0]['status'], "C5: a posted channel of post $id must stay posted.");
                $this->assertSame($remote, $now[0]['platform_post_id'], "C5: the platform post ID of $platform on post $id changed.");
            }
            foreach ($result['channels'] as $channel) {
                if ($channel['status'] === 'posted') {
                    $this->seen_posted[$id][$channel['platform']] = (string) $channel['platform_post_id'];
                }
            }
        }
    }

    /** C4: nothing but the cron job may call the publish route; no request but cron may carry a post to Hoolaha. */
    private function assertNoPublishCallFromRequests(): void
    {
        // Checked per action in quiet(); here only the global shape of the log.
        $this->assertGreaterThanOrEqual($this->seen_requests, count($this->fx->hoolaha->requests), 'The request log must only grow.');
    }

    private function publish_route_calls(): int
    {
        return count(array_filter($this->fx->hoolaha->requests, static fn ($r): bool => str_contains($r->path, '/api/publish/')));
    }

    /** Run an action that is not a cron run and require that it sent no share to Hoolaha (C4). */
    private function quiet(callable $fn): mixed
    {
        $before = count($this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts'));
        $out = $fn();
        $this->assertCount($before, $this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts'), 'C4: the share call must never happen in the request that publishes or edits the post, only in cron.');
        return $out;
    }

    /** C7: publishing a post that can never be shared (password, not a public post type) must not queue a share or leave a record, not even one the job would clear later. */
    private function publishing(int $id, callable $fn): void
    {
        $queued = fn (): int => count(array_filter($this->fx->snapshot()['cron'], static fn (array $e): bool => $e['args'] === [$id]));
        $was_public = $this->fx->wp->get_post_status($id) === 'publish';
        [$result, $jobs] = [$this->stored($id), $queued()];
        $this->quiet($fn);
        if (! $was_public && $this->fx->wp->get_post_status($id) === 'publish' && ! $this->live($id)) {
            $this->assertSame($result, $this->stored($id), "C7: post $id cannot be shared, yet publishing it left a share record.");
            $this->assertSame($jobs, $queued(), "C7: post $id cannot be shared, yet publishing it queued a share job.");
        }
    }

    /** C6: saving a post that is already public is not a first publication, so it must queue no share. */
    private function saved_queues_nothing(int $id, array $extra): void
    {
        $queued = fn (): int => count(array_filter($this->fx->snapshot()['cron'], static fn (array $e): bool => $e['args'] === [$id]));
        $was_public = $this->fx->wp->get_post_status($id) === 'publish';
        $before = $queued();
        $this->quiet(fn () => $this->fx->editor_save($id, $this->form($id) + $extra));
        if ($was_public) {
            $this->assertSame($before, $queued(), "C6: saving the already published post $id queued another share.");
        }
    }

    private function run_cron(string $fault): void
    {
        $hoolaha = $this->fx->hoolaha;
        // What was allowed to leave the site at this moment.
        $allowed = [];
        foreach (array_keys($this->posts) as $id) {
            if (! $this->disconnected && ! $this->no_scope && $this->live($id) && $this->posts[$id]['enabled']) {
                $allowed[$id] = true;
                if ($fault !== 'none') {
                    $this->tainted[$id] = true;
                }
            }
        }
        $before = count($hoolaha->posts);
        $calls = $this->publish_route_calls();
        $expected = [];
        foreach (array_keys($allowed) as $id) {
            $expected[$id] = $this->expected_text($id);
        }

        match ($fault) {
            'outage' => $hoolaha->outage = true,
            'rate_limit' => $hoolaha->rate_limit_next = 50,
            'server_error' => $hoolaha->force_status = 503,
            'quota' => $hoolaha->publish_quota_exceeded = true,
            'revoked' => $hoolaha->revoke_key($this->key),
            default => null,
        };
        if ($fault === 'revoked') {
            $this->broken = true;
        }
        try {
            $this->fx->run_due_cron();
        } finally {
            $hoolaha->outage = false;
            $hoolaha->rate_limit_next = 0;
            $hoolaha->force_status = null;
            $hoolaha->publish_quota_exceeded = false;
            if ($fault === 'revoked') {
                $hoolaha->restore_key($this->key);
            }
        }

        if ($this->no_scope) {
                        $this->assertSame($calls, $this->publish_route_calls(), 'C4: the plugin called the publish routes although it knows the key has no publish scope.');
        }
        $new = array_slice(array_values($hoolaha->posts), $before);
        foreach ($new as $created) {
            [$id] = array_map('intval', explode(':', (string) $created['key']));
            $this->assertArrayHasKey($id, $allowed, "C7/E7: post $id was shared while it was a draft, private, password protected, trashed, not a public post type, or had sharing switched off.");
            $this->assert_text($id, $expected[$id], (string) $created['text']);
        }
    }

    /**
     * Healthy network, enough time for the publish delay and every backoff: a post that was only ever published
     * must have been shared (C2, C7 scheduled posts).
     */
    private function settle(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->fx->advance_clock(31 * 60);
            $this->fx->run_due_cron();
        }
        if ($this->broken) {
            return;
        }
        foreach ($this->posts as $id => $model) {
            if ($model['dirty'] || isset($this->tainted[$id]) || ! $this->live($id) || ! $model['enabled']) {
                continue;
            }
            $sent = array_filter($this->fx->hoolaha->posts, static fn (array $p): bool => str_starts_with((string) $p['key'], $id . ':'));
            $this->assertNotSame([], $sent, "C2/C7: post $id is public, sharing is on and the network is healthy, yet it was never shared (a scheduled post must share when it goes live).");
        }
    }

    /** @return array<string, string> editor form fields that mirror the share choices of the post */
    private function form(int $id): array
    {
        $m = $this->posts[$id];
        return ($m['enabled'] ? ['hoolaha_share_enabled' => '1'] : []) + ($m['platforms'] !== [] ? ['hoolaha_share_platforms' => $m['platforms']] : []);
    }

    private function post_id(int $n): int
    {
        $ids = array_keys($this->posts);
        return $ids[$n % count($ids)];
    }

    /** Whether the post may be shared right now, from WordPress state alone (not the plugin's own check). */
    private function live(int $id): bool
    {
        $wp = $this->fx->wp;
        return $wp->get_post_status($id) === 'publish' && (string) $wp->get_post_field('post_password', $id) === '' && $this->posts[$id]['type'] !== 'wp_block';
    }

    /** @return array{0: string, 1: bool, 2: string} title, whether the excerpt is written by hand, link */
    private function expected_text(int $id): array
    {
        $m = $this->posts[$id];
        return [self::TITLES[$m['title']][1], self::EXCERPTS[$m['excerpt']] !== '', (string) $this->fx->wp->get_permalink($id)];
    }

    /** With no hand written excerpt WordPress derives one from the content, so only the frame is exact. */
    private function assert_text(int $id, array $expected, string $text): void
    {
        [$title, $manual, $link] = $expected;
        $this->assertStringEndsWith("\n\n" . $link, $text, "E7: the share of post $id must end with the link.");
        $this->assertStringStartsWith($title, $text, "E7: the share of post $id must start with the plain text title.");
        $this->assertStringNotContainsString(self::BODY_MARKER, $text, "E7: the share of post $id carried the post body.");
        if ($manual) {
            $this->assertSame($title . "\n\n" . self::EXCERPTS[$this->posts[$id]['excerpt']] . "\n\n" . $link, $text, "E7: the share of post $id must be title, excerpt and link, nothing else.");
        }
    }

    /** @return array{status: string, channels: list<array<string, mixed>>, updated_at: int}|null */
    private function stored(int $id): ?array
    {
        $raw = $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_RESULT, true);
        return is_array($raw) ? $raw : null;
    }

    protected function runs(): int
    {
        return 2500;
    }

    protected function maxActions(): int
    {
        return 24;
    }
}
