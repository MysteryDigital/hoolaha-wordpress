<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L04: importing Hoolaha articles as posts (B1 to B11, E5).
 *
 * The model below says which posts must exist after each import (single, bulk or the hourly auto-import
 * tick), in which status, with which disclosure, excerpt and SEO fields, and check() compares the whole
 * database with it after every call. Rules worth reading first: auto-import never publishes and never
 * writes more than 5 posts a run; a bulk import is the same as the single imports it stands for; SEO meta
 * is plain text; the hourly event exists exactly while auto-import is on, connected and a brand is set.
 */
final class ImportLaw extends Law
{
    private const SLUGS = ['alpha', 'beta', 'gamma', 'epsilon', 'zeta', 'eta', 'theta', 'iota'];
    private const ROLES = ['editor', 'author', 'contributor', 'administrator'];
    private const COVERS = ['none', 'ok', 'not_found', 'not_an_image', 'plain_http', 'private_host'];
    private const TEXTS = ['Written with AI.', 'This post was drafted by an AI assistant.'];
    private const DATES = ['none', 'today', 'yesterday', 'tomorrow', 'garbage', 'impossible'];
    private const TAG_SETS = ['', 'news', 'news, ai tools', ' spaced ,, commas , news '];

    private Plugin_Fixture $fx;

    private string $key;

    private string $brand;

    /** @var array<string, array{live: bool, cover: string, blank: bool, multiline: bool, edits: int}> */
    private array $upstream = [];

    /** @var array<string, mixed> import settings as saved by the administrator */
    private array $settings;

    /** @var array<int, array<string, mixed>> live imported posts by ID */
    private array $posts = [];

    /** @var array<int, string> foreign posts: ID => content */
    private array $foreign = [];

    private int $covers_stored = 0;

    private bool $outage = false;

    /** @var bool Hoolaha refuses the key and the plugin has probed it since: nothing can be listed or imported. */
    private bool $revoked = false;

    private bool $hostile = false;

    private bool $imported_ever = false;

    private bool $auto = false;

    private bool $connected = true;

    private bool $brand_set = true;

    /** @var array<string, true> slugs that ever had a post, trashed ones included: auto-import never brings them back */
    private array $ever = [];

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->connect($this->key, $this->brand);
        $this->fx->user('author');
        $this->fx->user('editor');
        $this->upstream = [];
        $this->posts = [];
        $this->foreign = [];
        $this->covers_stored = 0;
        $this->outage = false;
        $this->revoked = false;
        $this->hostile = false;
        $this->imported_ever = false;
        $this->auto = false;
        $this->connected = true;
        $this->brand_set = true;
        $this->ever = [];
        // Nothing was saved on the import form yet: these are the documented defaults (B5).
        $this->settings = ['status' => 'draft', 'author' => 0, 'tags' => '', 'disclosure_enabled' => false, 'disclosure_text' => '', 'disclosure_position' => 'bottom', 'auto_import' => false];
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        $slug = Gen::choice(self::SLUGS);
        // Only articles that were published upstream at some point: otherwise most calls would be no-ops.
        $known = Gen::choice(fn (): array => array_keys($this->upstream));
        $post = Gen::choice(fn (): array => array_keys($this->posts));
        $role = Gen::choice(self::ROLES);

        return [
            $this->action('publish_upstream', ['slug' => $slug, 'cover' => Gen::choice(self::COVERS), 'blank' => Gen::bool(), 'multiline' => Gen::bool()], function (string $slug, string $cover, bool $blank, bool $multiline): void {
                $multiline = $multiline && ! $blank;
                $excerpt = $blank ? '' : ($multiline ? "Line one\n\nLine <b>two</b> of {$slug}" : 'Excerpt of ' . $slug);
                $this->fx->hoolaha->add_article($this->brand, $slug, 'Article ' . $slug, "## Heading\n\nBody of {$slug} with **bold** and a [link](https://example.com/{$slug}).\n", $excerpt, $this->cover_url($slug, $cover));
                $this->upstream[$slug] = ['live' => true, 'cover' => $cover, 'blank' => $blank, 'multiline' => $multiline, 'edits' => 0];
            }),
            // Enough new articles at once to hit the 5 a run cap of an auto-import tick.
            $this->action('publish_all_upstream', [], function (): void {
                foreach (self::SLUGS as $slug) {
                    if (($this->upstream[$slug]['live'] ?? false) === false) {
                        $this->fx->hoolaha->add_article($this->brand, $slug, 'Article ' . $slug, "## Heading\n\nBody of {$slug} with **bold** and a [link](https://example.com/{$slug}).\n", 'Excerpt of ' . $slug);
                        $this->upstream[$slug] = ['live' => true, 'cover' => 'none', 'blank' => false, 'multiline' => false, 'edits' => 0];
                    }
                }
            }),
            $this->action('edit_upstream', ['slug' => $known], function (string $slug): void {
                if (($this->upstream[$slug]['live'] ?? false) === true) {
                    $this->fx->hoolaha->republish($this->brand, $slug);
                    ++$this->upstream[$slug]['edits'];
                }
            }),
            $this->action('remove_upstream', ['slug' => $known], function (string $slug): void {
                if (isset($this->upstream[$slug])) {
                    $this->fx->hoolaha->remove_article($this->brand, $slug);
                    $this->upstream[$slug]['live'] = false;
                }
            }),
            $this->action('import', ['role' => $role, 'slug' => $known], fn (string $role, string $slug) => $this->import($role, $slug, false)),
            $this->action('import_again_as_copy', ['role' => $role, 'slug' => $known], fn (string $role, string $slug) => $this->import($role, $slug, true)),
            $this->action('set_defaults', [
                'status' => Gen::choice(['draft', 'pending', 'publish', 'bogus']),
                'tags' => Gen::choice(self::TAG_SETS),
                'author' => Gen::choice(['none', 'author', 'editor']),
                'disclosure' => Gen::bool(),
                'text' => Gen::choice(self::TEXTS),
                'position' => Gen::choice(['top', 'bottom']),
                'auto' => Gen::bool(),
            ], function (string $status, string $tags, string $author, bool $disclosure, string $text, string $position, bool $auto): void {
                $this->fx->as_user('administrator');
                $author_id = $author === 'none' ? 0 : $this->fx->user($author);
                $form = ['status' => $status, 'author' => (string) $author_id, 'category' => '0', 'tags' => $tags, 'disclosure_text' => $text, 'disclosure_position' => $position]
                    + ($disclosure ? ['disclosure_enabled' => '1'] : []) + ($auto ? ['auto_import' => '1'] : []);
                $result = $this->fx->submit_settings(['hoolaha_import_settings' => $form]);
                $this->assertTrue($result->completed(), 'An administrator can save the import defaults (B4).');
                $this->settings = [
                    // An unknown status falls back to draft: nothing publishes by accident (B5).
                    'status' => $status === 'bogus' ? 'draft' : $status,
                    'author' => $author_id,
                    'tags' => $tags,
                    'disclosure_enabled' => $disclosure,
                    'disclosure_text' => $text,
                    'disclosure_position' => $position,
                    'auto_import' => $auto,
                ];
                $this->auto = $auto;
                $stored = (array) $this->fx->wp->get_option('hoolaha_import_settings', []);
                $this->assertSame($this->settings['status'], $stored['status'] ?? null, 'B4/B5: the saved default status is the chosen one, and anything unknown is a draft.');
            }),
            $this->action('auto_tick', [], fn () => $this->auto_tick()),
            $this->action('bulk_import', [
                'role' => Gen::choice([...self::ROLES, 'subscriber']),
                'a' => $known,
                'b' => $known,
                'count' => Gen::int(0, 2),
                'junk' => Gen::bool(),
                'nonce' => Gen::choice(['valid', 'valid', 'valid', 'missing', 'stale']),
            ], fn (string $role, string $a, string $b, int $count, bool $junk, string $nonce) => $this->bulk_import($role, array_slice([$a, $b, $a], 0, $count + 1), $junk, $nonce)),
            // B11: one click imports at most 20 articles, however many are ticked.
            $this->action('bulk_import_over_limit', [], function (): void {
                $slugs = [];
                for ($i = 1; $i <= 25; $i++) {
                    $slug = 'bulk-limit-' . $i;
                    if (($this->upstream[$slug]['live'] ?? false) === false) {
                        $this->fx->hoolaha->add_article($this->brand, $slug, 'Article ' . $slug, "Body of {$slug}.\n", 'Excerpt of ' . $slug);
                        $this->upstream[$slug] = ['live' => true, 'cover' => 'none', 'blank' => false, 'multiline' => false, 'edits' => 0];
                    }
                    $slugs[] = $slug;
                }
                $this->bulk_import('administrator', $slugs, false, 'valid');
            }),
            $this->action('filter_screen', ['from' => Gen::choice(self::DATES), 'to' => Gen::choice(self::DATES)], fn (string $from, string $to) => $this->filter_screen($from, $to)),
            $this->action('disconnect', [], function (): void {
                $this->fx->as_user('administrator');
                $this->assertTrue($this->fx->admin_post('hoolaha_disconnect')->completed(), 'A1: an administrator can disconnect.');
                $this->connected = false;
            })->when(fn () => $this->connected),
            // The probe needs Hoolaha: during an outage the connection would come back as unknown, which is a different law.
            $this->action('reconnect', [], function (): void {
                $this->fx->hoolaha->restore_key($this->key);
                $this->fx->connect($this->key, $this->brand);
                // Saving the same key does not probe again: after a refusal the person presses "Check again".
                $this->fx->admin_post('hoolaha_check_connection');
                $this->revoked = false;
                $this->connected = true;
                $this->brand_set = true;
            })->when(fn () => ! $this->outage && (! $this->connected || ! $this->brand_set)),
            // A revoked key must stop the hourly runs at once, or every run would only add a failure line to the activity log (B8).
            $this->action('refuse_key', ['revoke' => Gen::bool()], function (bool $revoke): void {
                $revoke ? $this->fx->hoolaha->revoke_key($this->key) : $this->fx->hoolaha->restore_key($this->key);
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_check_connection');
                $this->revoked = $revoke;
            })->when(fn () => $this->connected && ! $this->outage),
            $this->action('clear_brand', [], function (): void {
                $this->fx->as_user('administrator');
                $this->assertTrue($this->fx->submit_settings(['hoolaha_brand_id' => ''])->completed());
                $this->brand_set = false;
            })->when(fn () => $this->brand_set),
            $this->action('local_edit', ['id' => $post], function (int $id): void {
                $content = "<!-- wp:paragraph -->\n<p>Edited by hand {$id}.</p>\n<!-- /wp:paragraph -->";
                $this->fx->update_post($id, ['post_content' => $content]);
                $this->posts[$id]['content'] = $content;
                $this->posts[$id]['local'] = true;
            }),
            $this->action('trash_imported', ['id' => $post], function (int $id): void {
                $this->fx->trash_post($id);
                unset($this->posts[$id]);
            }),
            $this->action('write_own_post', [], function (): void {
                $this->fx->as_user('editor');
                $id = $this->fx->create_post();
                $this->foreign[$id] = $this->fx->wp->get_post($id)->post_content;
            }),
            $this->action('set_outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
                $this->outage = $on;
            }),
            $this->action('set_hostile', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->hostile = $on;
                $this->hostile = $on;
            }),
            $this->action('set_quota', ['used' => Gen::choice([0, 4])], function (int $used): void {
                $this->fx->hoolaha->quota = ['used' => $used, 'cap' => 4];
            }),
            $this->action('wait', ['seconds' => Gen::int(1, 3600)], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
            $this->action('open_articles_screen', ['role' => $role], fn (string $role) => $this->open_screen($role)),
        ];
    }

    private function cover_url(string $slug, string $kind): ?string
    {
        $web = $this->fx->web;
        switch ($kind) {
            case 'ok':
                return $web->image("https://img.example/{$slug}.png", 'png');
            case 'not_found':
                $web->exist('img.example');
                return "https://img.example/missing-{$slug}.png";
            case 'not_an_image':
                $web->respond("https://img.example/page-{$slug}.png", 200, '<html>not an image</html>', ['Content-Type' => 'image/png']);
                return "https://img.example/page-{$slug}.png";
            case 'plain_http':
                $web->image("http://img.example/plain-{$slug}.png", 'png');
                return "http://img.example/plain-{$slug}.png";
            case 'private_host':
                $web->host_at('lan.example', '10.0.0.5');
                $web->image("https://lan.example/{$slug}.png", 'png');
                return "https://lan.example/{$slug}.png";
            default:
                return null;
        }
    }

    /** @return list<int> IDs of live posts the plugin marked as imported, from the database. */
    private function live_ids(): array
    {
        $ids = $this->fx->wp->get_posts([
            'post_type' => 'post',
            'post_status' => ['publish', 'future', 'draft', 'pending', 'private'],
            'fields' => 'ids',
            'numberposts' => -1,
            'orderby' => 'ID',
            'order' => 'ASC',
            'meta_query' => [['key' => '_hoolaha_brand_id']],
        ]);
        return array_map('intval', $ids);
    }

    private function model_ids_of(string $slug): array
    {
        return array_keys(array_filter($this->posts, static fn (array $p): bool => $p['slug'] === $slug));
    }

    private function upstream_pub(string $slug): int
    {
        return (int) $this->fx->hoolaha->brands[$this->brand]['articles'][$slug]['published_at'];
    }

    private function import(string $role, string $slug, bool $copy): void
    {
        $user = $this->fx->as_user($role);
        $before = $this->model_ids_of($slug);
        $live = ($this->upstream[$slug]['live'] ?? false) === true;
        // A copy is offered only when upstream is newer than the latest imported post (B9).
        $newer = $before !== [] && $this->upstream_pub($slug) > $this->posts[max($before)]['pub'];
        $expect_new = $live && $this->can_reach_articles() && ($before === [] || ($copy && $newer));
        $can_publish = $role !== 'contributor';
        $status = $copy ? 'draft' : ($this->settings['status'] === 'publish' && ! $can_publish ? 'draft' : $this->settings['status']);

        $this->fx->wp->delete_transient("hoolaha_import_error_{$user}");
        $result = $this->fx->admin_post('hoolaha_import_article', ['slug' => $slug] + ($copy ? ['copy' => '1'] : []));
        $this->assertTrue($result->completed(), 'Importing ends in a redirect.');

        $after = array_diff($this->live_ids(), array_keys($this->posts));
        $this->assertCount($expect_new ? 1 : 0, $after, sprintf(
            'B2/B9: importing "%s" (copy=%s, already imported=%d, upstream newer=%s, live=%s, outage=%s) must create %d post(s).',
            $slug,
            $copy ? 'yes' : 'no',
            count($before),
            $newer ? 'yes' : 'no',
            $live ? 'yes' : 'no',
            $this->outage ? 'yes' : 'no',
            $expect_new ? 1 : 0
        ));
        if ($after === []) {
            if ($live && $this->outage) {
                $this->assertMatchesRegularExpression('/notice-error"[^>]*><p>[^<]+/', $this->fx->visit_screen('hoolaha-articles'), 'B6: when Hoolaha cannot be reached the editor sees why.');
            }
            return;
        }

        $id = array_values($after)[0];
        $this->assertFalse($this->fx->wp->get_transient("hoolaha_import_error_{$user}"), 'B3: an import whose cover failed must not leave an import error for the editor.');
        $this->record($id, $slug, $status, $user);
    }

    /** Whether the import code can read articles: connected, a brand ID saved, Hoolaha answering. */
    private function can_reach_articles(): bool
    {
        return $this->connected && $this->brand_set && ! $this->outage && ! $this->revoked;
    }

    /** Put a post the plugin just created into the model. */
    private function record(int $id, string $slug, string $status, int $user): void
    {
        $cover = $this->upstream[$slug]['cover'];
        $this->imported_ever = true;
        $this->ever[$slug] = true;
        if ($cover === 'ok') {
            ++$this->covers_stored;
        }
        $this->posts[$id] = [
            'slug' => $slug,
            'pub' => $this->upstream_pub($slug),
            'status' => $status,
            'author' => $this->settings['author'] > 0 ? $this->settings['author'] : $user,
            'tags' => array_values(array_filter(array_map('trim', explode(',', $this->settings['tags'])), static fn (string $t): bool => $t !== '')),
            'hostile' => $this->hostile,
            'blank' => $this->upstream[$slug]['blank'],
            'multiline' => $this->upstream[$slug]['multiline'],
            'edits' => $this->upstream[$slug]['edits'],
            'cover_ok' => $cover === 'ok',
            'disclosure' => $this->settings['disclosure_enabled'] ? [$this->settings['disclosure_text'], $this->settings['disclosure_position']] : null,
            'content' => $this->fx->wp->get_post($id)->post_content,
            'local' => false,
        ];
    }

    /** B8: one hour passes and wp-cron runs. */
    private function auto_tick(): void
    {
        $eligible = array_keys(array_filter($this->upstream, fn (array $a, string $slug): bool => $a['live'] && $this->model_ids_of($slug) === [] && ! isset($this->ever[$slug]), ARRAY_FILTER_USE_BOTH));
        $this->fx->advance_clock(3601);
        $this->fx->run_due_cron();
        $new = array_values(array_diff($this->live_ids(), array_keys($this->posts)));

        $on = $this->auto && $this->can_reach_articles();
        $this->assertLessThanOrEqual(5, count($new), 'B8: an auto-import run writes at most 5 posts.');
        $this->assertCount($on ? min(5, count($eligible)) : 0, $new, sprintf(
            'B8: with auto-import %s, %d new article(s) upstream, connected=%s, brand=%s, outage=%s, a run imports %d.',
            $this->auto ? 'on' : 'off',
            count($eligible),
            $this->connected ? 'yes' : 'no',
            $this->brand_set ? 'yes' : 'no',
            $this->outage ? 'yes' : 'no',
            $on ? min(5, count($eligible)) : 0
        ));
        $seen = [];
        foreach ($new as $id) {
            $slug = (string) $this->fx->wp->get_post_meta($id, '_hoolaha_article_slug', true);
            $this->assertContains($slug, $eligible, 'B8: auto-import only imports articles that were live, new and never imported or trashed.');
            $this->assertArrayNotHasKey($slug, $seen, 'B8/B2: one run never imports an article twice.');
            $seen[$slug] = true;
            $this->assertSame('draft', $this->fx->wp->get_post($id)->post_status, 'B5/B8: auto-import never publishes, whatever the default status says.');
            // wp-cron has no user: the post goes to the first administrator, never to author 0.
            $this->record($id, $slug, 'draft', $this->fx->user('administrator'));
        }
    }

    /**
     * B11: tick the given articles on the list and press "Import selected".
     *
     * @param list<string> $slugs
     */
    private function bulk_import(string $role, array $slugs, bool $junk, string $nonce): void
    {
        $user = $this->fx->as_user($role);
        $slugs = array_values(array_unique($slugs));
        $expected = [];
        // The screen takes the first 20 ticked articles and ignores the rest.
        foreach (array_slice($slugs, 0, 20) as $slug) {
            if (($this->upstream[$slug]['live'] ?? false) === true && $this->model_ids_of($slug) === []) {
                $expected[] = $slug;
            }
        }
        $allowed = $nonce === 'valid' && $role !== 'subscriber';
        $reached = $allowed && $this->can_reach_articles();
        $status = $this->settings['status'] === 'publish' && $role === 'contributor' ? 'draft' : $this->settings['status'];
        $this->fx->wp->delete_transient("hoolaha_import_summary_{$user}");

        $result = $this->fx->admin_post('hoolaha_bulk_import', ['slugs' => $junk ? [...$slugs, '../etc/passwd', 'a/b'] : $slugs], $nonce);
        $new = array_values(array_diff($this->live_ids(), array_keys($this->posts)));
        if (! $allowed) {
            $this->assertTrue($result->refused(), 'B11: a bulk import without a nonce or the capability is refused.');
            $this->assertSame([], $new, 'B11: a refused bulk import creates nothing.');
            return;
        }
        $this->assertTrue($result->completed(), 'B11: a bulk import ends in a redirect.');

        $made = [];
        foreach ($new as $id) {
            $slug = (string) $this->fx->wp->get_post_meta($id, '_hoolaha_article_slug', true);
            $made[] = $slug;
            $this->record($id, $slug, $status, $user);
        }
        sort($made);
        $want = $reached ? $expected : [];
        sort($want);
        $this->assertSame($want, $made, 'B11: a bulk import creates exactly the posts that importing each of the selected articles one by one would: nothing for articles already imported or gone, and the same status and defaults.');

        $summary = $this->fx->wp->get_transient("hoolaha_import_summary_{$user}");
        if ($this->can_reach_articles()) {
            $this->assertIsArray($summary, 'B11: the editor gets a per-article result after a bulk import.');
            $this->assertCount(count($made), array_filter($summary, static fn (string $line): bool => str_ends_with($line, ': imported.')), 'B11: the summary lists every imported article once.');
        }
    }

    /** B11: the date filter keeps the articles published between the two days and says so when a date is not valid. */
    private function filter_screen(string $from, string $to): void
    {
        $this->fx->as_user('administrator');
        $now = $this->fx->wp->now;
        $day = static fn (int $t): string => gmdate('Y-m-d', $t);
        $value = ['none' => '', 'today' => $day($now), 'yesterday' => $day($now - 86400), 'tomorrow' => $day($now + 86400), 'garbage' => 'x<b>1</b>', 'impossible' => '2026-02-30'];
        $screen = $this->fx->visit_screen('hoolaha-articles', ['from' => $value[$from], 'to' => $value[$to]]);
        if (! $this->can_reach_articles() || $this->hostile) {
            return;
        }
        $live = array_keys(array_filter($this->upstream, static fn (array $a): bool => $a['live']));
        if ($live === []) {
            // The empty list has no filter form: Hoolaha answers an unknown brand like an empty one.
            return;
        }
        $bad = in_array($from, ['garbage', 'impossible'], true) || in_array($to, ['garbage', 'impossible'], true);
        $lo = in_array($from, ['garbage', 'impossible'], true) ? '' : $value[$from];
        $hi = in_array($to, ['garbage', 'impossible'], true) ? '' : $value[$to];
        $swapped = $lo !== '' && $hi !== '' && $lo > $hi;
        if ($swapped) {
            $lo = $hi = '';
        }
        $reported = str_contains($screen, 'That date is not valid') || str_contains($screen, 'date is after the');
        $this->assertSame($bad || $swapped, $reported, 'B11: an invalid date range is reported, a valid one is not.');
        $this->assertStringNotContainsString('<b>1</b>', $screen, 'E5: the date parameter is never printed raw.');
        foreach ($live as $slug) {
            $published = $day($this->upstream_pub($slug));
            $in = ($lo === '' || $published >= $lo) && ($hi === '' || $published <= $hi);
            $this->assertSame($in, str_contains($screen, "<td>Article {$slug}</td>"), "B11: {$slug} (published {$published}) is listed exactly when it is inside the filter ({$lo} to {$hi}).");
        }
    }

    private function open_screen(string $role): void
    {
        $this->fx->as_user($role);
        $screen = $this->fx->visit_screen('hoolaha-articles');
        // A refused key has its own Reconnect notice (NoticesLaw): the list stays empty.
        if (! $this->connected || ! $this->brand_set || $this->revoked) {
            return;
        }
        if ($this->outage) {
            $this->assertMatchesRegularExpression('/notice-error"[^>]*><p>[^<]+/', $screen, 'B6: with Hoolaha unreachable the list says so instead of showing nothing.');
            return;
        }
        $live = array_keys(array_filter($this->upstream, static fn (array $a): bool => $a['live']));
        if ($live === []) {
            $this->assertStringContainsString('hoolaha.net', $screen, 'B6: with no articles the editor gets a link to Hoolaha.');
            $this->assertStringContainsString('brand ID may be wrong', $screen, 'B6: Hoolaha cannot tell an unknown brand ID from an empty brand, so the empty list says the ID may be wrong.');
        }
        if ((int) $this->fx->hoolaha->quota['used'] >= (int) $this->fx->hoolaha->quota['cap']) {
            $this->assertStringContainsString('notice-warning', $screen, 'B6: an used-up monthly quota is shown.');
            $this->assertStringContainsString('hoolaha.net', $screen, 'B6: the used-up quota notice links to Hoolaha.');
        }
        if ($this->hostile) {
            return;
        }
        foreach ($live as $slug) {
            $this->assertMatchesRegularExpression('#<td>Article ' . $slug . '</td>#', $screen, "B1: the live article {$slug} is listed.");
            $ids = $this->model_ids_of($slug);
            $newer = $ids !== [] && $this->upstream_pub($slug) > $this->posts[max($ids)]['pub'];
            $this->assertSame($newer, $this->row_says_newer($screen, $slug), "B9: the list offers a newer version of {$slug} exactly when Hoolaha has one.");
        }
    }

    private function row_says_newer(string $screen, string $slug): bool
    {
        return (bool) preg_match('#<td>Article ' . $slug . '</td><td>[^<]*</td><td>Newer version available</td>#', $screen);
    }

    protected function check(): void
    {
        $this->assertSame(array_keys($this->posts), $this->live_ids(), 'B2/B9: the live imported posts are exactly the ones the model made, no duplicates and nothing lost.');

        foreach ($this->posts as $id => $m) {
            $post = $this->fx->wp->get_post($id);
            $this->assertSame($m['status'], $post->post_status, "B5: post {$id} has status {$m['status']}: it is published only when the owner opted in and the user may publish.");
            $this->assertSame($m['content'], $post->post_content, "B9: post {$id} must not change after the import ({$m['slug']}), a local edit is never overwritten.");
            $this->assertSame((int) $m['author'], (int) $post->post_author, "B4: post {$id} has the default author.");
            $names = $this->fx->wp->post_term_names($id, 'post_tag');
            $expected = $m['tags'];
            sort($names);
            sort($expected);
            $this->assertSame($expected, $names, "B4: post {$id} has the default tags.");
            $this->assertSame($this->brand, $this->fx->wp->get_post_meta($id, '_hoolaha_brand_id', true), 'Imported posts carry the brand ID.');
            $this->assertSame($m['slug'], $this->fx->wp->get_post_meta($id, '_hoolaha_article_slug', true), 'Imported posts carry the article slug.');

            // A blank upstream excerpt becomes a plain-text start of the body.
            $excerpt = $m['blank'] ? "Heading Body of {$m['slug']} with bold and a link." . str_repeat(' Updated.', $m['edits']) : 'Excerpt of ' . $m['slug'];
            if (! $m['hostile']) {
                $this->assertSame('Article ' . $m['slug'], $post->post_title, "B1: post {$id} has the article title.");
            }
            if (! $m['hostile'] && ! $m['multiline']) {
                $this->assertSame($excerpt, $post->post_excerpt, "B10: post {$id} has the article excerpt.");
            }
            foreach (['title' => ['_yoast_wpseo_title', 'rank_math_title', $post->post_title], 'description' => ['_yoast_wpseo_metadesc', 'rank_math_description', $post->post_excerpt]] as $what => [$yoast, $rank, $field]) {
                $values = [(string) $this->fx->wp->get_post_meta($id, $yoast, true), (string) $this->fx->wp->get_post_meta($id, $rank, true)];
                $this->assertSame($values[0], $values[1], "B10: post {$id} has the same SEO {$what} for Yoast SEO and Rank Math.");
                if ($field !== '' && ! $m['hostile']) {
                    $this->assertNotSame('', $values[0], "B10: post {$id} has an SEO {$what}.");
                }
                // Plain text: SEO plugins print it inside <title> and meta attributes.
                $this->assertDoesNotMatchRegularExpression('/<[a-z\/!?]|[\r\n]/i', $values[0], "E5/B10: the SEO {$what} of post {$id} is plain text.");
                if (! $m['hostile'] && ($what === 'title' || ! $m['multiline'])) {
                    $this->assertSame($field, $values[0], "B10: the SEO {$what} of post {$id} is the post's own {$what}.");
                }
            }
            $this->assertSame($m['cover_ok'], (int) $this->fx->wp->get_post_thumbnail_id($id) > 0, "B3/B10: post {$id} has a featured image exactly when the cover could be downloaded; a failing cover never blocks the import.");

            // E5: the body and title are untrusted, even when stored by a local edit later.
            $this->assertDoesNotMatchRegularExpression('/<\s*(script|iframe|object|embed)\b/i', $post->post_content, "E5: post {$id} contains no active element.");
            $this->assertDoesNotMatchRegularExpression('/<[^>]*\son[a-z]+\s*=/i', $post->post_content, "E5: post {$id} contains no event handler.");
            $this->assertDoesNotMatchRegularExpression('/href\s*=\s*["\']\s*javascript:/i', $post->post_content, "E5: post {$id} has no javascript: link.");
            $this->assertDoesNotMatchRegularExpression('/<[a-z]/i', $post->post_title, "E5: the title of post {$id} has no markup.");
            $this->assertDoesNotMatchRegularExpression('/<[a-z]/i', $post->post_excerpt, "E5: the excerpt of post {$id} has no markup.");

            if (! $m['local']) {
                $this->check_disclosure($id, $post->post_content, $m['disclosure']);
            }
        }

        $scheduled = $this->fx->wp->wp_next_scheduled('hoolaha_auto_import') !== false;
        $this->assertSame($this->auto && $this->connected && $this->brand_set && ! $this->revoked, $scheduled, 'B8: the hourly auto-import event exists exactly while auto-import is on, the site is connected and a brand ID is set, and not otherwise (off, disconnected, no brand or a key Hoolaha refuses unschedules it).');

        foreach ($this->foreign as $id => $content) {
            $this->assertSame($content, $this->fx->wp->get_post($id)->post_content, "Post {$id} was not imported and must stay untouched.");
        }

        $this->assertCount($this->covers_stored, $this->fx->wp->attachments(), 'E6/B3: exactly the covers that were valid images were saved to the media library.');
        $this->assertSame([], $this->fx->wp->leaked_temp_files(), 'E6: a refused cover leaves no downloaded file behind.');
        foreach ($this->fx->traffic() as $request) {
            $this->assertSame('https', $request->scheme, 'E6: nothing is requested over plain http, covers included.');
            $this->assertFalse($request->host === 'lan.example' && $request->outcome === 'sent', 'E6: a cover on a private address is never fetched.');
        }
        if (! $this->imported_ever) {
            $this->assertSame([], $this->fx->wp->attachments(), 'Nothing was imported, so there is no media.');
        }
    }

    /** @param array{0: string, 1: string}|null $disclosure */
    private function check_disclosure(int $id, string $content, ?array $disclosure): void
    {
        foreach (self::TEXTS as $text) {
            $count = substr_count($content, '<p>' . $text . '</p>');
            if ($disclosure === null || $disclosure[0] !== $text) {
                $this->assertSame(0, $count, "B7: post {$id} has no disclosure unless it was switched on at import time, and then only its text.");
            } else {
                $this->assertSame(1, $count, "B7: post {$id} has the disclosure exactly once.");
            }
        }
        if ($disclosure !== null) {
            $note = "<!-- wp:paragraph -->\n<p>{$disclosure[0]}</p>\n<!-- /wp:paragraph -->";
            $this->assertTrue(
                $disclosure[1] === 'top' ? str_starts_with($content, $note) : str_ends_with($content, $note),
                "B7: the disclosure of post {$id} is at the {$disclosure[1]} of the article."
            );
        }
    }

    protected function runs(): int
    {
        return 1200;
    }

    protected function maxActions(): int
    {
        return 30;
    }
}
