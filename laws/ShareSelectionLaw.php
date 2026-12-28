<?php

declare(strict_types=1);

namespace Laws;

use Hoolaha\Urls;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L09: which channels and which words a share carries. Stories C1 (defaults, link to Hoolaha when nothing is
 * connected), C3 (channels per post), C8 (caption override), C9 (only public post types leave the site).
 *
 * C8 preview, C9 categories and post type settings, C10 approval, C11 image and C12 share time are not built:
 * ShareSelectionUnbuiltLaw holds them as skipped.
 */
final class ShareSelectionLaw extends Law
{
    private const ALL = ['linkedin', 'x', 'facebook', 'bluesky'];

    private const CAPTIONS = ['', '   ', 'Big news today!', "Line one\nLine two", 'long'];

    private const MAX_CAPTION = 1000;

    private Plugin_Fixture $fx;

    private ?string $other_brand = null;

    private string $key;

    private string $brand;

    /** @var list<string> channels connected upstream */
    private array $connected = [];

    /** @var list<string> site defaults as last saved */
    private array $defaults = [];

    /** @var array<int, array{enabled: bool, own: list<string>, caption: int}> */
    private array $posts = [];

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
                $this->connected = array_values(array_unique([...$this->connected, $platform]));
            }),
            $this->action('disconnect_channel', ['platform' => Gen::choice(self::ALL)], function (string $platform): void {
                $this->fx->hoolaha->disconnect_channel($this->brand, $platform);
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
                $before = [
                    $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_ENABLED, true),
                    $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_PLATFORMS, true),
                    $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_CAPTION, true),
                ];
                $this->fx->editor_save($id, ['hoolaha_share_enabled' => '1', 'hoolaha_share_platforms' => ['myspace', 'x'], 'hoolaha_share_caption' => 'forged'], 'valid', $nonce);
                $after = [
                    $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_ENABLED, true),
                    $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_PLATFORMS, true),
                    $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_CAPTION, true),
                ];
                if ($nonce === 'valid') {
                    $this->assertSame(['x'], (array) $after[1], 'C3: only known channel ids may be stored for a post.');
                    // The form is now what the model must expect.
                    $this->posts[$id] = ['enabled' => true, 'own' => ['x'], 'caption' => -1];
                } else {
                    $this->assertSame($before, $after, "C3: a share box save with a $nonce nonce must change nothing.");
                }
            })->when($has_posts),
            $this->action('forged_defaults', [], function (): void {
                $this->fx->submit_settings(['hoolaha_share_settings' => ['platforms' => ['myspace', 'linkedin']]]);
                $this->defaults = ['linkedin'];
                $this->assertSame(['linkedin'], (array) ($this->fx->wp->get_option('hoolaha_share_settings')['platforms'] ?? []), 'C1: only known channel ids may be stored as defaults.');
            }),
            $this->action('wait', ['seconds' => Gen::choice([1, 120, 299, 301, 900])], function (int $seconds): void {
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
            }),
            $this->action('set_defaults', ['mask' => Gen::int(0, 15)], function (int $mask): void {
                $offered = $this->boxes($this->fx->visit_screen('hoolaha'), 'hoolaha_share_settings[platforms][]');
                $chosen = $this->subset(array_keys($offered), $mask);
                $this->fx->submit_settings(['hoolaha_share_settings' => ['platforms' => $chosen]]);
                $this->defaults = $chosen;
                $this->assertSame($chosen, (array) ($this->fx->wp->get_option('hoolaha_share_settings')['platforms'] ?? []), 'C1: the chosen defaults must be stored as chosen.');
            }),
            $this->action('create_draft', [], function (): void {
                $id = $this->fx->create_post(['post_title' => 'A post', 'post_excerpt' => 'A fine excerpt.']);
                $this->posts[$id] = ['enabled' => true, 'own' => [], 'caption' => 0];
            })->when(fn (): bool => count($this->posts) < 4),
            $this->action('edit_share_box', ['post' => Gen::int(0, 99), 'enabled' => Gen::bool(), 'mask' => Gen::int(0, 15), 'caption' => Gen::int(0, 4)], function (int $n, bool $enabled, int $mask, int $caption): void {
                $id = $this->post_id($n);
                $offered = $this->boxes($this->fx->visit_screen('post', ['post' => $id]), 'hoolaha_share_platforms[]');
                $own = $this->subset(array_keys($offered), $mask);
                $this->posts[$id] = ['enabled' => $enabled, 'own' => $own, 'caption' => $caption];
                $this->fx->editor_save($id, $this->form($id));
                $this->assertSame($enabled ? '1' : '0', (string) $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_ENABLED, true), 'C3: the per post switch must be stored as set.');
            })->when($has_posts),
            $this->action('publish', ['post' => Gen::int(0, 99)], function (int $n): void {
                $id = $this->post_id($n);
                $this->fx->editor_save($id, $this->form($id) + ['post_status' => 'publish']);
            })->when($has_posts),
            $this->action('run_cron', [], function (): void {
                $this->fx->advance_clock(61);
                $before = count($this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts'));
                $this->fx->run_due_cron();
                // Requests, not created posts: Hoolaha refuses a share to a channel that is not connected and creates nothing.
                $this->inspect(array_slice($this->fx->hoolaha->requests_to('POST', '/api/publish/v1/posts'), $before));
            }),
        ];
    }

    protected function check(): void
    {
        // The stored choices only ever hold platforms Hoolaha supports (C3); anything else is dropped on save.
        $stored = (array) ($this->fx->wp->get_option('hoolaha_share_settings')['platforms'] ?? []);
        $this->assertSame([], array_diff($stored, self::ALL), 'C1: a default channel the plugin does not know was stored.');
        foreach (array_keys($this->posts) as $id) {
            $own = (array) $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_PLATFORMS, true);
            $this->assertSame([], array_diff(array_filter($own), self::ALL), "C3: post $id stored a channel the plugin does not know.");
        }
    }

    /** @param list<\Laws\Support\Http_Request> $created share calls made in this cron run */
    private function inspect(array $created): void
    {
        foreach ($created as $request) {
            $share = (array) $request->json();
            [$id] = array_map('intval', explode(':', (string) $request->header('Idempotency-Key')));
            $post = $this->posts[$id];
            $this->assertTrue($post['enabled'], "C3: post $id was shared although sharing was switched off for it.");
            $effective = $post['own'] !== [] ? $post['own'] : $this->defaults;
            $this->assertEqualsCanonicalizing($effective, $share['platforms'], "C3: post $id must go to the channels chosen for it, else the site defaults.");
            // The PRD does not say what to send when a channel was disconnected upstream after it was chosen.
            // The plugin sends the choice as saved and Hoolaha refuses it (422); the refusal must be shown, not hidden.
            $stale = array_values(array_diff($share['platforms'], $this->connected));
            if ($stale !== []) {
                $result = (array) $this->fx->wp->get_post_meta($id, \Hoolaha\Data::META_SHARE_RESULT, true);
                $this->assertSame('failed', $result['status'] ?? null, 'C1: post ' . $id . ' was sent to ' . implode(', ', $stale) . ', not connected any more, and the refusal by Hoolaha is not shown as failed.');
            }
            $this->assert_text($id, (string) $share['text']);
        }
    }

    /** C8: the caption replaces the title and excerpt, the link is always added. */
    private function assert_text(int $id, string $text): void
    {
        $caption = $this->posts[$id]['caption'] === -1 ? 'forged' : self::CAPTIONS[$this->posts[$id]['caption']];
        $caption = $caption === 'long' ? str_repeat('x', self::MAX_CAPTION + 200) : trim($caption);
        $link = (string) $this->fx->wp->get_permalink($id);
        if ($caption === '') {
            $this->assertSame("A post\n\nA fine excerpt.\n\n" . $link, $text, "C8: with no caption the title, excerpt and link are sent (post $id).");
            return;
        }
        $this->assertSame(mb_substr($caption, 0, self::MAX_CAPTION) . "\n\n" . $link, $text, "C8: the caption must be sent instead of the default text, followed by the link (post $id).");
    }

    /** @return array<string, string> editor form fields that mirror the share box */
    private function form(int $id): array
    {
        $m = $this->posts[$id];
        $caption = $m['caption'] === -1 ? 'forged' : self::CAPTIONS[$m['caption']];
        return ($m['enabled'] ? ['hoolaha_share_enabled' => '1'] : [])
            + ($m['own'] !== [] ? ['hoolaha_share_platforms' => $m['own']] : [])
            + ['hoolaha_share_caption' => $caption === 'long' ? str_repeat('x', self::MAX_CAPTION + 200) : $caption];
    }

    /**
     * Checkboxes with this field name in a page: value => whether ticked.
     *
     * @return array<string, bool>
     */
    private function boxes(string $html, string $name): array
    {
        preg_match_all('/<input type="checkbox" name="' . preg_quote($name, '/') . '" value="([a-z]+)"([^>]*)\/>/', $html, $m, PREG_SET_ORDER);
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

    private function post_id(int $n): int
    {
        $ids = array_keys($this->posts);
        return $ids[$n % count($ids)];
    }

    protected function runs(): int
    {
        return 600;
    }

    protected function maxActions(): int
    {
        return 18;
    }
}
