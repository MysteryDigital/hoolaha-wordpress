<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L04: importing Hoolaha articles as posts (B1, B2, B4, B5, B6, B7, B9, B10 excerpt and cover, E5).
 *
 * The model below says which posts must exist after each import, in which status, with which
 * disclosure, and check() compares the whole database with it after every call. B8, B10 SEO
 * fields and B11 are not built: see ImportUnbuiltStoriesLaw.
 */
final class ImportLaw extends Law
{
    private const SLUGS = ['alpha', 'beta', 'gamma', 'epsilon'];
    private const ROLES = ['editor', 'author', 'contributor', 'administrator'];
    private const COVERS = ['none', 'ok', 'not_found', 'not_an_image', 'plain_http', 'private_host'];
    private const TEXTS = ['Written with AI.', 'This post was drafted by an AI assistant.'];
    private const TAG_SETS = ['', 'news', 'news, ai tools', ' spaced ,, commas , news '];

    private Plugin_Fixture $fx;

    private string $key;

    private string $brand;

    /** @var array<string, array{live: bool, cover: string}> */
    private array $upstream = [];

    /** @var array<string, mixed> import settings as saved by the administrator */
    private array $settings;

    /** @var array<int, array<string, mixed>> live imported posts by ID */
    private array $posts = [];

    /** @var array<int, string> foreign posts: ID => content */
    private array $foreign = [];

    private int $covers_stored = 0;

    private bool $outage = false;

    private bool $hostile = false;

    private bool $imported_ever = false;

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
        $this->hostile = false;
        $this->imported_ever = false;
        // Nothing was saved on the import form yet: these are the documented defaults (B5).
        $this->settings = ['status' => 'draft', 'author' => 0, 'tags' => '', 'disclosure_enabled' => false, 'disclosure_text' => '', 'disclosure_position' => 'bottom'];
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
            $this->action('publish_upstream', ['slug' => $slug, 'cover' => Gen::choice(self::COVERS)], function (string $slug, string $cover): void {
                $this->fx->hoolaha->add_article($this->brand, $slug, 'Article ' . $slug, "## Heading\n\nBody of {$slug} with **bold** and a [link](https://example.com/{$slug}).\n", 'Excerpt of ' . $slug, $this->cover_url($slug, $cover));
                $this->upstream[$slug] = ['live' => true, 'cover' => $cover];
            }),
            $this->action('edit_upstream', ['slug' => $known], function (string $slug): void {
                if (($this->upstream[$slug]['live'] ?? false) === true) {
                    $this->fx->hoolaha->republish($this->brand, $slug);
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
            ], function (string $status, string $tags, string $author, bool $disclosure, string $text, string $position): void {
                $this->fx->as_user('administrator');
                $author_id = $author === 'none' ? 0 : $this->fx->user($author);
                $form = ['status' => $status, 'author' => (string) $author_id, 'category' => '0', 'tags' => $tags, 'disclosure_text' => $text, 'disclosure_position' => $position]
                    + ($disclosure ? ['disclosure_enabled' => '1'] : []);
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
                ];
                $stored = (array) $this->fx->wp->get_option('hoolaha_import_settings', []);
                $this->assertSame($this->settings['status'], $stored['status'] ?? null, 'B4/B5: the saved default status is the chosen one, and anything unknown is a draft.');
            }),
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
        $expect_new = $live && ! $this->outage && ($before === [] || ($copy && $newer));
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
                $this->assertMatchesRegularExpression('/notice-error"><p>[^<]+/', $this->fx->visit_screen('hoolaha-articles'), 'B6: when Hoolaha cannot be reached the editor sees why.');
            }
            return;
        }

        $id = array_values($after)[0];
        $this->assertFalse($this->fx->wp->get_transient("hoolaha_import_error_{$user}"), 'B3: an import whose cover failed must not leave an import error for the editor.');
        $cover = $this->upstream[$slug]['cover'];
        $this->imported_ever = true;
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
            'cover_ok' => $cover === 'ok',
            'disclosure' => $this->settings['disclosure_enabled'] ? [$this->settings['disclosure_text'], $this->settings['disclosure_position']] : null,
            'content' => $this->fx->wp->get_post($id)->post_content,
            'local' => false,
        ];
    }

    private function open_screen(string $role): void
    {
        $this->fx->as_user($role);
        $screen = $this->fx->visit_screen('hoolaha-articles');
        if ($this->outage) {
            $this->assertMatchesRegularExpression('/notice-error"><p>[^<]+/', $screen, 'B6: with Hoolaha unreachable the list says so instead of showing nothing.');
            return;
        }
        $live = array_keys(array_filter($this->upstream, static fn (array $a): bool => $a['live']));
        if ($live === []) {
            $this->assertStringContainsString('hoolaha.net', $screen, 'B6: with no articles the editor gets a link to Hoolaha.');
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

            if (! $m['hostile']) {
                $this->assertSame('Article ' . $m['slug'], $post->post_title, "B1: post {$id} has the article title.");
                $this->assertSame('Excerpt of ' . $m['slug'], $post->post_excerpt, "B10: post {$id} has the article excerpt.");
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
        return 400;
    }

    protected function maxActions(): int
    {
        return 18;
    }
}
