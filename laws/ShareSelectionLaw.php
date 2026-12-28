<?php

declare(strict_types=1);

namespace Laws;

use Hoolaha\Data;
use Hoolaha\Share\Share_Result;
use Hoolaha\Urls;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L09: which posts, channels and words a share carries, and when. Stories C1 (defaults, link to Hoolaha when
 * nothing is connected), C3 (channels per post, a channel gone from Hoolaha is not sent), C8 (caption and preview),
 * C9 (only the chosen post types and categories leave the site), C10 (nothing is sent before approval),
 * C12 (never before the chosen time). C11 (image) is blocked: ShareSelectionUnbuiltLaw holds it as skipped.
 *
 * The model keeps, per post, what the user did; the rules compare every request, every stored result and every
 * page with it. The 301 second waits before a job run empty the 5 minute channel cache, so what Hoolaha has
 * connected at that moment is exactly what the job may send to.
 */
final class ShareSelectionLaw extends Law
{
    private const ALL = ['linkedin', 'x', 'facebook', 'bluesky'];

    private const CAPTIONS = ['', '   ', 'Big news today!', "Line one\nLine two", 'long'];

    private const MAX_CAPTION = 1000;

    /** The value format of an HTML datetime-local field. */
    private const TIME_FORMAT = 'Y-m-d\TH:i';

    private Plugin_Fixture $fx;

    private ?string $other_brand = null;

    private string $key;

    private string $brand;

    /** @var list<string> channels connected upstream */
    private array $connected = [];

    /** @var list<string> site defaults as last saved */
    private array $defaults = [];

    /** @var list<string> post types the site shares */
    private array $types = ['post'];

    /** @var list<int> category IDs the site shares, empty means all */
    private array $cats = [];

    private bool $approval = false;

    /** @var array<int, array{enabled: bool, own: list<string>, caption: int, type: string, cat: int, at: ?int, ignored: bool, published: bool, queued: bool, awaiting: bool, consumed: bool}> */
    private array $posts = [];

    /** @var array<int, array{int, string}> post => caption model and the text the editor previewed */
    private array $previewed = [];

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->connect($this->key, $this->brand);
        $this->fx->as_user('administrator');
        $this->other_brand = null;
        $this->connected = [];
        $this->defaults = [];
        $this->posts = [];
        $this->types = ['post'];
        $this->cats = [];
        $this->approval = false;
        $this->previewed = [];
        foreach ([2 => 'News', 3 => 'Notes'] as $id => $name) {
            $this->fx->wp->blog->terms['category'][$id] = ['term_id' => $id, 'name' => $name, 'slug' => strtolower($name)];
        }
        $this->fx->wp->blog->next_term = 10;
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        $has_posts = fn (): bool => $this->posts !== [];

        return [
            $this->action('connect_channel', ['platform' => Gen::choice(self::ALL)], function (string $platform): void {
                $this->fx->hoolaha->connect_channel($this->brand, $platform, '@' . $platform);
                $this->expire_channel_cache();
                $this->connected = array_values(array_unique([...$this->connected, $platform]));
            }),
            $this->action('disconnect_channel', ['platform' => Gen::choice(self::ALL)], function (string $platform): void {
                $this->fx->hoolaha->disconnect_channel($this->brand, $platform);
                $this->expire_channel_cache();
                $this->connected = array_values(array_diff($this->connected, [$platform]));
            }),
            // Another brand of the same account: its channels must never be offered or shared to (C1).
            $this->action('connect_other_brand_channel', ['platform' => Gen::choice(self::ALL)], function (string $platform): void {
                $this->other_brand ??= $this->fx->hoolaha->add_brand();
                $this->fx->hoolaha->connect_channel($this->other_brand, $platform, '@other');
            }),
            // A forged or stale editor form: unknown channel ids, or a bad share nonce, must change nothing (C3).
            $this->action('forged_share_box', ['post' => Gen::int(0, 99), 'nonce' => Gen::choice(['valid', 'stale', 'garbage', 'missing'])], function (int $n, string $nonce): void {
                $id = $this->post_id($n);
                $keys = [Data::META_SHARE_ENABLED, Data::META_SHARE_PLATFORMS, Data::META_SHARE_CAPTION, Data::META_SHARE_AT, Data::META_SHARE_AT_IGNORED];
                $read = fn (): array => array_map(fn (string $key) => $this->fx->wp->get_post_meta($id, $key, true), $keys);
                $before = $read();
                $this->fx->editor_save($id, ['hoolaha_share_enabled' => '1', 'hoolaha_share_platforms' => ['myspace', 'x'], 'hoolaha_share_caption' => 'forged'], 'valid', $nonce);
                if ($nonce === 'valid') {
                    $this->assertSame(['x'], (array) $this->fx->wp->get_post_meta($id, Data::META_SHARE_PLATFORMS, true), 'C3: only known channel ids may be stored for a post.');
                    // The form is now what the model must expect: no share time was posted, so none is kept.
                    $this->posts[$id] = ['enabled' => true, 'own' => ['x'], 'caption' => -1, 'at' => null, 'ignored' => false] + $this->posts[$id];
                    $this->after_box_save($id);
                } else {
                    $this->assertSame($before, $read(), "C3: a share box save with a $nonce nonce must change nothing.");
                }
            })->when($has_posts),
            $this->action('forged_defaults', [], function (): void {
                $this->save_site(['myspace', 'linkedin']);
                $this->defaults = ['linkedin'];
                $this->assertSame(['linkedin'], (array) ($this->fx->wp->get_option('hoolaha_share_settings')['platforms'] ?? []), 'C1: only known channel ids may be stored as defaults.');
            }),
            $this->action('wait', ['seconds' => Gen::choice([1, 120, 299, 301, 900, 3700, 90000])], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
            // Past the 5 minute channel cache, so what the page offers must be exactly what Hoolaha has (C1).
            $this->action('open_settings_fresh', [], function (): void {
                $this->fx->advance_clock(301);
                $html = $this->fx->visit_screen('hoolaha');
                $offered = $this->boxes($html, 'hoolaha_share_settings[platforms][]');
                $this->assertEqualsCanonicalizing($this->connected, array_keys($offered), 'C1: the default channel list must be exactly the channels connected in Hoolaha.');
                if ($this->connected === []) {
                    $this->assertStringContainsString('href="' . Urls::connections() . '"', $html, 'C1: with no channel connected the settings must link to Hoolaha to connect one.');
                } else {
                    $this->assertStringNotContainsString('No channel is connected', $html, 'C1: the "no channel" text must go away once a channel is connected.');
                }
                foreach ($offered as $platform => $checked) {
                    $this->assertSame(in_array($platform, $this->defaults, true), $checked, "C1: $platform must be ticked exactly when it is a saved default.");
                }
                $this->assert_rules_shown($html);
            }),
            $this->action('set_defaults', ['mask' => Gen::int(0, 15)], function (int $mask): void {
                $offered = $this->boxes($this->fx->visit_screen('hoolaha'), 'hoolaha_share_settings[platforms][]');
                $chosen = $this->subset(array_keys($offered), $mask);
                $this->save_site($chosen);
                $this->defaults = $chosen;
                $this->assertSame($chosen, (array) ($this->fx->wp->get_option('hoolaha_share_settings')['platforms'] ?? []), 'C1: the chosen defaults must be stored as chosen.');
            }),
            // C9, C10: the post types, the categories and the approval switch are stored as chosen and shown as stored.
            $this->action('set_rules', ['types' => Gen::choice([['post'], ['post', 'page'], ['page'], []]), 'cats' => Gen::choice([[], [1], [2], [2, 3], [3, 1]]), 'approval' => Gen::bool()], function (array $types, array $cats, bool $approval): void {
                $this->types = $types === [] ? ['post'] : $types; // None ticked falls back to posts, as the label says.
                $this->cats = $cats;
                $this->approval = $approval;
                $this->save_site($this->defaults, $types);
                $html = $this->fx->visit_screen('hoolaha');
                $this->assert_rules_shown($html);
                $this->assertArrayNotHasKey('attachment', $this->boxes($html, 'hoolaha_share_settings[post_types][]'), 'C9: media files are never a post type to share.');
                $stored = (array) $this->fx->wp->get_option('hoolaha_share_settings');
                $this->assertEqualsCanonicalizing($this->types, (array) $stored['post_types'], 'C9: the chosen post types must be stored as chosen.');
                $this->assertEqualsCanonicalizing($this->cats, array_map('intval', (array) $stored['categories']), 'C9: the chosen categories must be stored as chosen.');
                $this->assertSame($approval, ! empty($stored['require_approval']), 'C10: the approval switch must be stored as chosen.');
            }),
            $this->action('create_draft', ['type' => Gen::choice(['post', 'post', 'page']), 'cat' => Gen::choice([1, 2, 3])], function (string $type, int $cat): void {
                $id = $this->fx->create_post(['post_title' => 'A post', 'post_excerpt' => 'A fine excerpt.', 'post_type' => $type, 'post_category' => [$cat]]);
                $this->posts[$id] = ['enabled' => true, 'own' => [], 'caption' => 0, 'type' => $type, 'cat' => $cat, 'at' => null, 'ignored' => false, 'published' => false, 'queued' => false, 'awaiting' => false, 'consumed' => false];
            })->when(fn (): bool => count($this->posts) < 4),
            // The common path of approval in one step: the site requires it, a post is published, and it must wait (C10).
            $this->action('publish_under_approval', ['caption' => Gen::int(0, 4)], function (int $caption): void {
                $this->types = ['post'];
                $this->cats = [];
                $this->approval = true;
                $this->save_site($this->defaults);
                $id = $this->fx->create_post(['post_title' => 'A post', 'post_excerpt' => 'A fine excerpt.']);
                $this->posts[$id] = ['enabled' => true, 'own' => ['linkedin'], 'caption' => $caption, 'type' => 'post', 'cat' => 1, 'at' => null, 'ignored' => false, 'published' => true, 'queued' => true, 'awaiting' => true, 'consumed' => false];
                $this->fx->editor_save($id, $this->form($id) + ['post_status' => 'publish']);
                $result = (array) $this->fx->wp->get_post_meta($id, Data::META_SHARE_RESULT, true);
                $this->assertSame('awaiting_approval', $result['status'] ?? null, 'C10: with approval required a published post must wait for approval.');
                $this->assertSame([], $this->events($id), 'C10: a post that waits for approval must have no job queued.');
            })->when(fn (): bool => count($this->posts) < 4),
            // The block editor (REST) saves the categories after the status change: the first publication must still queue a share for a post that ends up in a shared category (C9).
            $this->action('rest_publish_then_categorise', ['cat' => Gen::choice([2, 3])], function (int $cat): void {
                $this->types = ['post'];
                $this->cats = [$cat];
                $this->defaults = ['linkedin'];
                // The job sends only to channels in the cached list, so the channel must be connected upstream before the job runs.
                $this->fx->hoolaha->connect_channel($this->brand, 'linkedin', '@linkedin');
                $this->connected = array_values(array_unique([...$this->connected, 'linkedin']));
                $this->save_site($this->defaults);
                $this->fx->advance_clock(301); // An older cached list has expired: the job asks Hoolaha itself.
                $id = $this->fx->create_post(['post_title' => 'A post', 'post_excerpt' => 'A fine excerpt.']);
                $this->fx->publish_post($id);
                $this->fx->request('rest', fn () => $this->fx->wp->set_object_terms($id, [$cat], 'category'));
                $this->posts[$id] = ['enabled' => true, 'own' => [], 'caption' => 0, 'type' => 'post', 'cat' => $cat, 'at' => null, 'ignored' => false, 'published' => true, 'queued' => true, 'awaiting' => $this->approval, 'consumed' => false];
                $this->assertCount($this->approval ? 0 : 1, $this->events($id), 'C9: a post published before its categories were saved must still queue its share.');
            })->when(fn (): bool => count($this->posts) < 4),
            // A time is chosen for a share that waits, then the job wakes up early: it must not send (C12).
            $this->action('wake_early', ['post' => Gen::int(0, 99)], function (int $n): void {
                $waiting = array_keys(array_filter($this->posts, static fn (array $post): bool => $post['queued'] && ! $post['awaiting'] && ! $post['consumed']));
                $id = $waiting[$n % count($waiting)];
                $this->posts[$id]['at'] = intdiv($this->fx->wp->now + 3600, 60) * 60;
                $this->posts[$id]['ignored'] = false;
                $this->fx->editor_save($id, $this->form($id));
                $this->fx->wp->wp_schedule_single_event($this->fx->wp->now, Data::CRON_SHARE, [$id]);
                $this->run_jobs(0);
            })->when(fn (): bool => array_filter($this->posts, static fn (array $post): bool => $post['queued'] && ! $post['awaiting'] && ! $post['consumed']) !== []),
            // A post moves to another category after it was published: the job must look at the category it has then (C9).
            $this->action('set_category', ['post' => Gen::int(0, 99), 'cat' => Gen::choice([1, 2, 3])], function (int $n, int $cat): void {
                $id = $this->post_id($n);
                if ($this->posts[$id]['type'] === 'post') {
                    $this->fx->wp->set_object_terms($id, [$cat], 'category');
                    $this->posts[$id]['cat'] = $cat;
                }
            })->when($has_posts),
            // C8: a blank caption written by something other than the editor form (REST, another plugin) still falls back to title and excerpt.
            $this->action('blank_caption_written_elsewhere', ['post' => Gen::int(0, 99), 'blank' => Gen::choice(['', "  \n "])], function (int $n, string $blank): void {
                $id = $this->post_id($n);
                $this->fx->request('rest', fn () => $this->fx->wp->update_post_meta($id, Data::META_SHARE_CAPTION, $blank));
                $this->posts[$id]['caption'] = 1;
            })->when($has_posts),
            $this->action('edit_share_box', ['post' => Gen::int(0, 99), 'enabled' => Gen::bool(), 'mask' => Gen::int(0, 15), 'caption' => Gen::int(0, 4), 'offset' => Gen::choice([null, -3600, 120, 3600, 90000])], function (int $n, bool $enabled, int $mask, int $caption, ?int $offset): void {
                $id = $this->post_id($n);
                $offered = $this->boxes($this->fx->visit_screen('post', ['post' => $id]), 'hoolaha_share_platforms[]');
                $own = $this->subset(array_keys($offered), $mask);
                $now = $this->fx->wp->now;
                $stamp = $offset === null ? null : intdiv($now + $offset, 60) * 60;
                // C12: a time that is not in the future is ignored, and the page says so.
                $ignored = $stamp !== null && $stamp <= $now;
                $this->posts[$id] = ['enabled' => $enabled, 'own' => $own, 'caption' => $caption, 'at' => $ignored ? null : $stamp, 'ignored' => $ignored] + $this->posts[$id];
                $this->fx->editor_save($id, $this->form($id) + ($stamp === null ? [] : ['hoolaha_share_at' => gmdate(self::TIME_FORMAT, $stamp)]));
                $this->assertSame($enabled ? '1' : '0', (string) $this->fx->wp->get_post_meta($id, Data::META_SHARE_ENABLED, true), 'C3: the per post switch must be stored as set.');
                $this->assertSame($ignored || $stamp === null ? 0 : $stamp, (int) $this->fx->wp->get_post_meta($id, Data::META_SHARE_AT, true), 'C12: the share time is stored when it is in the future, else dropped.');
                $this->after_box_save($id);
                $this->assert_editor($id);
            })->when($has_posts),
            $this->action('publish', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $first = ! $this->posts[$id]['published'];
                $this->fx->editor_save($id, $this->form($id) + ['post_status' => 'publish']);
                $this->posts[$id]['ignored'] = false;
                if ($first) {
                    // A post type the settings do not share queues nothing, now or ever (C9, C6). The category is tested when the job runs, because the block editor saves it after the status change.
                    $this->posts[$id]['published'] = true;
                    $this->posts[$id]['queued'] = in_array($this->posts[$id]['type'], $this->types, true);
                    $this->posts[$id]['awaiting'] = $this->posts[$id]['queued'] && $this->approval;
                }
                $this->after_box_save($id);
            })->when($has_posts),
            // C10: only a user who may publish and edit the post, with a good nonce, releases a waiting share.
            $this->action('approve', ['post' => Gen::int(0, 99), 'target' => Gen::choice(['waiting', 'waiting', 'any']), 'nonce' => Gen::choice(['valid', 'valid', 'stale', 'garbage', 'missing']), 'role' => Gen::choice(['administrator', 'editor', 'author', 'contributor', 'subscriber'])], function (int $n, string $target, string $nonce, string $role): void {
                $waiting = array_keys(array_filter($this->posts, static fn (array $post): bool => $post['awaiting']));
                $id = $target === 'waiting' && $waiting !== [] ? $waiting[$n % count($waiting)] : $this->post_id($n);
                $calls = fn (): int => count($this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts'));
                $state = fn (): array => [$this->fx->wp->get_post_meta($id, Data::META_SHARE_RESULT, true), $this->events($id)];
                $before = $state();
                $sent = $calls();
                $this->fx->as_user($role);
                try {
                    $this->fx->admin_post('hoolaha_share_approve', ['post_id' => $id], $nonce, 'hoolaha_share_approve_' . $id);
                } finally {
                    $this->fx->as_user('administrator');
                }
                $this->assertSame($sent, $calls(), 'C10: approving only queues the share, it never calls Hoolaha.');
                $works = $nonce === 'valid' && in_array($role, ['administrator', 'editor'], true) && $this->posts[$id]['awaiting'] && $this->allowed($id);
                if (! $works) {
                    $this->assertSame($before, $state(), "C10: approving as $role with a $nonce nonce must change nothing.");
                    return;
                }
                $this->posts[$id]['awaiting'] = false;
                $result = (array) $this->fx->wp->get_post_meta($id, Data::META_SHARE_RESULT, true);
                $this->assertSame('scheduled', $result['status'] ?? null, 'C10: an approved share must be queued.');
                $events = $this->events($id);
                $this->assertCount(1, $events, 'C10: approval must queue exactly one job.');
                $this->assertGreaterThanOrEqual($this->posts[$id]['at'] ?? 0, $events[0], 'C12: the job of an approved share must not be due before the chosen time.');
            })->when($has_posts),
            $this->action('run_cron', [], function (): void {
                $this->run_jobs(301);
            }),
            // Something wakes the job early: a duplicate or manual cron event. It must send nothing it should not (C10, C12, C9).
            $this->action('stray_event', ['post' => Gen::int(0, 99)], function (int $n): void {
                $published = array_keys(array_filter($this->posts, static fn (array $post): bool => $post['published']));
                $id = $published[$n % count($published)];
                $this->fx->wp->wp_schedule_single_event($this->fx->wp->now, Data::CRON_SHARE, [$id]);
                $this->run_jobs(0);
            })->when(fn (): bool => array_filter($this->posts, static fn (array $post): bool => $post['published']) !== []),
            // Everything that was queued has run once the longest wait is over, and nothing is left waiting (C2, C10, C12).
            $this->action('settle', [], function (): void {
                for ($i = 0; $i < 3; $i++) {
                    $this->run_jobs(90000);
                }
                $this->assertSame([], array_filter($this->fx->wp->cron_events(), static fn (array $e): bool => $e['hook'] === Data::CRON_SHARE), 'C12: a share job is still queued three days after every chosen time.');
                foreach ($this->posts as $id => $post) {
                    if ($post['queued'] && ! $post['awaiting']) {
                        $this->assertTrue($post['consumed'], "C2/C10/C12: post $id was queued and released but its job never ran.");
                    }
                }
            }),
        ];
    }

    protected function check(): void
    {
        // The stored choices only ever hold platforms Hoolaha supports (C3); anything else is dropped on save.
        $stored = (array) ($this->fx->wp->get_option('hoolaha_share_settings')['platforms'] ?? []);
        $this->assertSame([], array_diff($stored, self::ALL), 'C1: a default channel the plugin does not know was stored.');
        foreach ($this->posts as $id => $post) {
            // C12: the one waiting job is queued for the chosen time, not for now (the job's own check is only a safety net).
            if ($post['queued'] && ! $post['awaiting'] && ! $post['consumed'] && $post['at'] !== null) {
                $events = $this->events($id);
                $this->assertCount(1, $events, "C12: post $id must have exactly one job queued.");
                $this->assertGreaterThanOrEqual($post['at'], $events[0], "C12: the job of post $id is queued before its chosen time.");
            }
        }
        foreach (array_keys($this->posts) as $id) {
            $own = (array) $this->fx->wp->get_post_meta($id, Data::META_SHARE_PLATFORMS, true);
            $this->assertSame([], array_diff(array_filter($own), self::ALL), "C3: post $id stored a channel the plugin does not know.");
        }
    }

    /**
     * Run the due jobs after a wait and compare every post with what the rules allow.
     *
     * A job is due when its queued time has come. For each, the model decides whether it may send, and to which
     * channels: those chosen that Hoolaha has connected right now. No other post may be sent at all.
     */
    private function run_jobs(int $wait): void
    {
        $this->fx->advance_clock($wait);
        $now = $this->fx->wp->now;
        $due = [];
        foreach ($this->fx->wp->cron_events() as $event) {
            if ($event['hook'] === Data::CRON_SHARE && $event['timestamp'] <= $now) {
                $due[(int) $event['args'][0]] = true;
            }
        }
        $before = count($this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts'));
        $this->fx->run_due_cron();
        $made = array_slice($this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts'), $before);

        $by_post = [];
        foreach ($made as $request) {
            [$id] = array_map('intval', explode(':', (string) $request->header('Idempotency-Key')));
            $by_post[$id][] = $request;
        }
        foreach (array_keys($by_post) as $id) {
            $post = $this->posts[$id];
            $this->assertArrayHasKey($id, $due, $post['awaiting'] ? "C10: post $id was sent while it waits for approval." : "C12/C6: post $id was sent without a job that was due.");
        }
        foreach (array_keys($due) as $id) {
            $this->check_job($id, $by_post[$id] ?? [], $now);
        }
    }

    /** @param list<\Laws\Support\Http_Request> $requests what the job of this post sent in this run */
    private function check_job(int $id, array $requests, int $now): void
    {
        $post = $this->posts[$id];
        $reasons = [
            $post['consumed'] => "C2/C6: post $id was sent a second time by a job that had no share waiting.",
            ! $post['published'] || ! $post['queued'] => "C9/C6: post $id was shared although the settings did not share it when it was published.",
            $post['awaiting'] => "C10: post $id was shared before it was approved.",
            ! $this->allowed($id) => "C9: post $id was shared although its post type or category is not shared now.",
            ! $post['enabled'] => "C3: post $id was shared although sharing was switched off for it.",
            $this->effective($id) === [] => "C3: post $id was shared although no channel is chosen for it.",
            $post['at'] !== null && $post['at'] > $now => "C12: post $id was shared before its chosen time.",
        ];
        $blocked = $reasons[true] ?? null;
        if ($blocked !== null) {
            $this->assertSame([], $requests, $blocked);
            if (! $post['queued'] || $post['awaiting'] || $post['consumed']) {
                return; // No share is waiting: the stray job found nothing to do.
            }
            if ($post['at'] !== null && $post['at'] > $now) {
                $later = array_filter($this->events($id), static fn (int $t): bool => $t >= $post['at']);
                $this->assertNotSame([], $later, "C12: post $id has a chosen time in the future and its job must wait for it, not be dropped.");
            } else {
                $this->posts[$id]['consumed'] = true; // The job found the post no longer shareable and dropped it.
            }
            return;
        }
        $this->posts[$id]['consumed'] = true;
        $effective = $this->effective($id);
        $send = array_values(array_intersect($effective, $this->connected));
        $gone = array_values(array_diff($effective, $send));
        $result = (array) $this->fx->wp->get_post_meta($id, Data::META_SHARE_RESULT, true);
        $channels = [];
        foreach ((array) ($result['channels'] ?? []) as $channel) {
            $channels[(string) $channel['platform']] = $channel;
        }
        foreach ($gone as $platform) {
            $this->assertSame('skipped', $channels[$platform]['status'] ?? null, "C1: $platform of post $id is not connected in Hoolaha any more, so it must be recorded as skipped.");
            $this->assertSame(Share_Result::CHANNEL_GONE, $channels[$platform]['reason'] ?? null, "C1: the skipped $platform of post $id must say the channel is no longer connected.");
        }
        if ($send === []) {
            $this->assertSame([], $requests, "C1: every chosen channel of post $id is gone, so nothing may be sent.");
            $this->assertSame('failed', $result['status'] ?? null, "C1: post $id had no connected channel left and must be stored as failed.");
            $this->assertNotSame('', (string) ($result['message'] ?? ''), "C1: the failed share of post $id must say why.");
            return;
        }
        $this->assertCount(1, $requests, "C2: post $id must be sent exactly once.");
        $request = $requests[0];
        $share = (array) $request->json();
        $this->assertEqualsCanonicalizing($send, $share['platforms'], "C3: post $id must go to the chosen channels that are connected, no other.");
        $this->assertGreaterThanOrEqual((int) ($post['at'] ?? 0), $request->at, "C12: post $id was sent before its chosen time.");
        $this->assert_text($id, (string) $share['text']);
        if (isset($this->previewed[$id]) && $this->previewed[$id][0] === $post['caption']) {
            $this->assertSame($this->previewed[$id][1], (string) $share['text'], "C8: the preview of post $id must be exactly the text that was sent.");
        }
    }

    /** C8: the caption replaces the title and excerpt, the link is always added. */
    private function expected_text(int $id): string
    {
        $caption = $this->posts[$id]['caption'] === -1 ? 'forged' : self::CAPTIONS[$this->posts[$id]['caption']];
        $caption = $caption === 'long' ? str_repeat('x', self::MAX_CAPTION + 200) : trim($caption);
        $link = (string) $this->fx->wp->get_permalink($id);
        if ($caption === '') {
            return "A post\n\nA fine excerpt.\n\n" . $link;
        }
        return mb_substr($caption, 0, self::MAX_CAPTION) . "\n\n" . $link;
    }

    private function assert_text(int $id, string $text): void
    {
        $this->assertSame($this->expected_text($id), $text, "C8: the text sent for post $id must be the caption, or title and excerpt when the caption is blank, then the link.");
    }

    /** The editor page of a post: the preview, the share time field and the note about an ignored time (C8, C9, C12). */
    private function assert_editor(int $id): void
    {
        $post = $this->posts[$id];
        $html = $this->fx->visit_screen('post', ['post' => $id]);
        if (! $this->allowed($id)) {
            $this->assertStringNotContainsString('name="hoolaha_share_caption"', $html, "C9: the share box of post $id must offer nothing when the settings do not share it.");
            return;
        }
        $this->assertSame(1, preg_match('/<pre class="hoolaha-share-preview"[^>]*>(.*?)<\/pre>/s', $html, $m), "C8: the editor of post $id must preview the text.");
        $preview = html_entity_decode($m[1], ENT_QUOTES);
        $this->assertSame($this->expected_text($id), $preview, "C8: the preview of post $id must be the text that will be sent.");
        $this->previewed[$id] = [$post['caption'], $preview];
        $this->assertSame($post['ignored'], str_contains($html, 'It was ignored.'), "C12: the note about an ignored share time of post $id must show exactly after an ignored time.");
        $this->assertSame($post['at'] !== null, str_contains($html, 'value="' . gmdate(self::TIME_FORMAT, (int) $post['at']) . '"') && $post['at'] !== null, "C12: the share time field of post $id must show the stored time.");
    }

    /** A share that waits for approval is dropped when saving leaves no channel to share to. */
    private function after_box_save(int $id): void
    {
        if ($this->posts[$id]['awaiting'] && $this->effective($id) === []) {
            $this->posts[$id]['awaiting'] = false;
            $this->posts[$id]['queued'] = false;
        }
    }

    /** What the site settings page must show for post types, categories and approval (C9, C10). */
    private function assert_rules_shown(string $html): void
    {
        $types = array_keys(array_filter($this->boxes($html, 'hoolaha_share_settings[post_types][]')));
        $this->assertEqualsCanonicalizing($this->types, $types, 'C9: the settings must tick exactly the post types that are shared.');
        $cats = array_map('intval', array_keys(array_filter($this->boxes($html, 'hoolaha_share_settings[categories][]'))));
        $this->assertEqualsCanonicalizing($this->cats, $cats, 'C9: the settings must tick exactly the categories that are shared.');
        $approval = $this->boxes($html, 'hoolaha_share_settings[require_approval]');
        $this->assertSame($this->approval, $approval['1'] ?? null, 'C10: the settings must tick the approval box exactly when approval is required.');
    }

    /** Post type and category are both allowed by the site settings. */
    private function allowed(int $id): bool
    {
        $post = $this->posts[$id];
        return in_array($post['type'], $this->types, true)
            && ($this->cats === [] || $post['type'] !== 'post' || in_array($post['cat'], $this->cats, true));
    }

    /** @return list<string> channels the post goes to if it goes anywhere */
    private function effective(int $id): array
    {
        $post = $this->posts[$id];
        return ! $post['enabled'] ? [] : ($post['own'] !== [] ? $post['own'] : $this->defaults);
    }

    /** @return list<int> queued times of the share job of one post */
    private function events(int $id): array
    {
        $out = [];
        foreach ($this->fx->wp->cron_events() as $event) {
            if ($event['hook'] === Data::CRON_SHARE && $event['args'] === [$id]) {
                $out[] = $event['timestamp'];
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Save the share section of the settings page with the rules the model holds.
     *
     * @param list<string>      $platforms default channels as submitted
     * @param list<string>|null $types     post types as submitted, null for the model's
     */
    private function save_site(array $platforms, ?array $types = null): void
    {
        $this->fx->submit_settings(['hoolaha_share_settings' => [
            'platforms' => $platforms,
            'post_types' => $types ?? $this->types,
            'categories' => $this->cats,
        ] + ($this->approval ? ['require_approval' => '1'] : [])]);
    }

    /** @return array<string, string> editor form fields that mirror the share box */
    private function form(int $id): array
    {
        $m = $this->posts[$id];
        $caption = $m['caption'] === -1 ? 'forged' : self::CAPTIONS[$m['caption']];
        return ($m['enabled'] ? ['hoolaha_share_enabled' => '1'] : [])
            + ($m['own'] !== [] ? ['hoolaha_share_platforms' => $m['own']] : [])
            + ($m['at'] !== null ? ['hoolaha_share_at' => gmdate(self::TIME_FORMAT, $m['at'])] : [])
            + ['hoolaha_share_caption' => $caption === 'long' ? str_repeat('x', self::MAX_CAPTION + 200) : $caption];
    }

    /**
     * Checkboxes with this field name in a page: value => whether ticked.
     *
     * @return array<string, bool>
     */
    private function boxes(string $html, string $name): array
    {
        preg_match_all('/<input type="checkbox" name="' . preg_quote($name, '/') . '" value="([a-z0-9]+)"([^>]*)\/>/', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $box) {
            $out[$box[1]] = str_contains($box[2], 'checked');
        }
        return $out;
    }

    /**
     * @param list<string> $from
     * @return list<string>
     */
    private function subset(array $from, int $mask): array
    {
        $out = [];
        foreach (array_values($from) as $i => $item) {
            if (($mask >> $i) & 1) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * The plugin keeps the channel list for five minutes. A job in that window works from the old list: a channel gone upstream is then refused by Hoolaha (ShareRetryLaw, channel_gone). This law asks what the job does with the real list, so a change upstream expires the cache.
     */
    private function expire_channel_cache(): void
    {
        $this->fx->wp->delete_transient('hoolaha_channels_' . md5($this->brand));
    }

    private function post_id(int $n): int
    {
        $ids = array_keys($this->posts);
        return $ids[$n % count($ids)];
    }

    protected function runs(): int
    {
        return 500;
    }

    protected function maxActions(): int
    {
        return 22;
    }
}
