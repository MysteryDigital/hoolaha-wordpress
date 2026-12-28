<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Fake_Hoolaha;
use Laws\Support\Http_Request;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L10 (stories E7, E8, E9, D3): whatever the site owner and visitors do, the only traffic is to
 * Hoolaha, only while a key is saved, never from a front-end request, and it never carries
 * content or people that were not chosen for sharing.
 */
final class OutboundDataLaw extends Law
{
    private Plugin_Fixture $fx;

    private string $key;

    private string $brand;

    private bool $connected = false;

    private int $serial = 0;

    /** Traffic count when the last key went away; nothing may be added while no key is saved (E8). */
    private ?int $quiet_from = 0;

    /** @var array<int, array{title: string, body: string, meta: string, public: bool}> post id => canaries; public = was ever shareable */
    private array $posts = [];

    /** @var list<string> text that must never leave the site: comments, emails, logins */
    private array $private_strings = [];

    /** @var list<string> */
    private array $slugs = [];

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->as_user('administrator');
        $this->connected = false;
        $this->quiet_from = 0;
        $this->serial = 0;
        $this->posts = [];
        // The author's address is known to WordPress and must not travel with the post.
        $this->private_strings = ['author@example.test'];
        $this->slugs = [];
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    /** Run an operation and return the requests it caused. @return list<Http_Request> */
    private function observe(callable $fn): array
    {
        $before = count($this->fx->traffic());
        $fn();
        return array_slice($this->fx->traffic(), $before);
    }

    private function token(string $what): string
    {
        return sprintf('canary-%s-%04dx', $what, ++$this->serial);
    }

    private function post_id(int $pick): ?int
    {
        $ids = array_keys($this->posts);
        return $ids === [] ? null : $ids[$pick % count($ids)];
    }

    protected function actions(): array
    {
        return [
            $this->action('connect', [], function (): void {
                $sent = $this->observe(fn () => $this->fx->connect($this->key, $this->brand));
                // Saving a key checks it with Hoolaha at once. No call at all would mean the plugin cannot reach Hoolaha (a wrong base URL), and the HTTPS check below would pass for nothing.
                $this->assertNotSame([], $sent, 'E8: saving a key must check it with Hoolaha.');
                $this->quiet_from = null;
                // Sharing must be on, or the share payload (E7) would never be sent and so never be checked.
                $this->fx->hoolaha->connect_channel($this->brand, 'linkedin');
                $this->fx->submit_settings(['hoolaha_share_settings' => ['platforms' => ['linkedin']]]);
                $this->connected = true;
            })->when(fn (): bool => ! $this->connected),
            $this->action('disconnect', [], function (): void {
                $this->fx->as_user('administrator');
                $sent = $this->observe(fn () => $this->fx->admin_post('hoolaha_disconnect'));
                $this->connected = false;
                $this->assertSame([], $sent, 'E8: disconnecting must not call Hoolaha.');
                $this->quiet_from = count($this->fx->traffic());
            })->when(fn (): bool => $this->connected),
            $this->action('create_post', ['kind' => Gen::choice(['draft', 'pending', 'private', 'protected', 'published'])], function (string $kind): void {
                $this->fx->as_user('author');
                $t = ['title' => $this->token('title'), 'body' => $this->token('body'), 'meta' => $this->token('meta'), 'public' => false];
                $args = ['post_title' => $t['title'], 'post_content' => "<!-- wp:paragraph -->\n<p>" . str_repeat('filler ', 80) . "{$t['body']}</p>\n<!-- /wp:paragraph -->"];
                $args['post_status'] = match ($kind) {
                    'pending' => 'pending',
                    'private' => 'private',
                    'published' => 'publish',
                    default => 'draft',
                };
                if ($kind === 'protected') {
                    $args['post_password'] = 'secret';
                }
                $sent = $this->observe(function () use ($args, &$id): void {
                    $id = $this->fx->create_post($args);
                });
                $t['public'] = $kind === 'published';
                $this->posts[$id] = $t;
                $this->fx->request('rest', fn () => $this->fx->wp->update_post_meta($id, 'other_plugin_note', $t['meta']));
                $this->assertSame([], $sent, 'C4: creating a post must not call Hoolaha in the same request.');
            }),
            $this->action('publish', ['pick' => Gen::int(0, 20)], function (int $pick): void {
                $id = $this->post_id($pick);
                $this->fx->as_user('editor');
                $this->fx->publish_post($id);
                // A password stays on the post, so it still does not count as public.
                $this->posts[$id]['public'] = $this->posts[$id]['public'] || (string) $this->fx->wp->get_post($id)->post_password === '';
            })->when(fn (): bool => $this->posts !== []),
            $this->action('unpublish_or_private', ['pick' => Gen::int(0, 20), 'to' => Gen::choice(['draft', 'private', 'trash'])], function (int $pick, string $to): void {
                $id = $this->post_id($pick);
                $this->fx->as_user('editor');
                $to === 'trash' ? $this->fx->trash_post($id) : $this->fx->set_post_status($id, $to);
            })->when(fn (): bool => $this->posts !== []),
            $this->action('edit_post', ['pick' => Gen::int(0, 20), 'suffix' => Gen::string()], function (int $pick, string $suffix): void {
                $id = $this->post_id($pick);
                $this->fx->as_user('editor');
                $this->fx->editor_save($id, ['post_excerpt' => 'x' . substr(preg_replace('/\W/', '', $suffix), 0, 8)]);
            })->when(fn (): bool => $this->posts !== []),
            $this->action('create_user', ['role' => Gen::choice(['subscriber', 'contributor', 'author', 'editor'])], function (string $role): void {
                $n = $this->token('user');
                $login = $n;
                $email = "{$n}@canary.test";
                $this->private_strings[] = $login;
                $this->private_strings[] = $email;
                $this->fx->wp->add_user($role, ['login' => $login, 'email' => $email]);
            }),
            $this->action('add_comment', ['pick' => Gen::int(0, 20)], function (int $pick): void {
                $text = $this->token('comment');
                $this->private_strings[] = $text;
                $post = $this->post_id($pick) ?? 1;
                $sent = $this->observe(fn () => $this->fx->request('front', fn () => $this->fx->wp->hooks->run_action('comment_post', [$pick + 1, 1, ['comment_content' => $text, 'comment_post_ID' => $post, 'comment_author_email' => "{$text}@canary.test"]])));
                $this->assertSame([], $sent, 'D3: a visitor comment must not call Hoolaha.');
            }),
            $this->action('upstream_article', [], function (): void {
                $slug = 'article-' . ++$this->serial;
                $this->fx->hoolaha->add_article($this->brand, $slug);
                $this->slugs[] = $slug;
            }),
            $this->action('import', ['pick' => Gen::int(0, 20)], function (int $pick): void {
                $this->fx->as_user('editor');
                $slug = $this->slugs[$pick % count($this->slugs)];
                $this->fx->admin_post('hoolaha_import_article', ['slug' => $slug]);
            })->when(fn (): bool => $this->slugs !== []),
            $this->action('front_request', ['pick' => Gen::int(0, 20), 'with_post' => Gen::bool()], function (int $pick, bool $with_post): void {
                $this->fx->as_visitor();
                $id = $with_post ? $this->post_id($pick) : null;
                $sent = $this->observe(fn () => $this->fx->front_request($id));
                $this->assertSame([], $sent, 'D3, E9: a page view by a visitor must never cause a request to Hoolaha.');
            }),
            $this->action('view_admin', ['screen' => Gen::choice(['plugins', 'dashboard', 'edit-post', 'hoolaha', 'hoolaha-articles'])], function (string $screen): void {
                $this->fx->as_user('administrator');
                $this->fx->visit_screen($screen);
            }),
            $this->action('wait_and_cron', ['seconds' => Gen::int(1, 4000)], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
                $sent = $this->observe(fn () => $this->fx->run_due_cron());
                if (! $this->connected) {
                    $this->assertSame([], $sent, 'E8: no scheduled job may call Hoolaha while no key is saved.');
                }
                foreach ($sent as $request) {
                    if (! str_contains($request->url, '/publish/v1/posts')) {
                        continue;
                    }
                    $id = (int) $request->header('Idempotency-Key');
                    $post = $this->fx->wp->get_post($id);
                    $this->assertTrue($post && $post->post_status === 'publish' && (string) $post->post_password === '', "E7: post $id left the site while it was not public (draft, private, trashed or password protected).");
                }
            }),
        ];
    }

    protected function check(): void
    {
        $traffic = $this->fx->traffic();
        foreach ($traffic as $request) {
            $this->assertContains($request->host, Fake_Hoolaha::HOSTS, "E9: the plugin may only talk to Hoolaha, it sent {$request->method} {$request->url}.");
            $this->assertSame('https', $request->scheme, 'E9: requests to Hoolaha must use HTTPS.');
            $dump = $request->dump();
            foreach ($this->private_strings as $secret) {
                $this->assertStringNotContainsString($secret, $dump, 'E7: comments, user emails and logins must never be sent to Hoolaha.');
            }
            foreach ($this->posts as $id => $post) {
                $this->assertStringNotContainsString($post['body'], $dump, "E7: the body of post {$id} must not be sent (only title, link, excerpt and chosen image).");
                $this->assertStringNotContainsString($post['meta'], $dump, "E7: post meta of post {$id} must never be sent.");
                if (! $post['public']) {
                    $this->assertStringNotContainsString($post['title'], $dump, "E7: the title of post {$id} was never public (draft, pending, private or password protected) and must not be sent.");
                }
            }
        }
        if ($this->quiet_from !== null) {
            $this->assertCount($this->quiet_from, $traffic, 'E8: a request left the site while no key was saved.');
        }
        if (! $this->connected) {
            // Nothing may follow a disconnect; earlier requests are fine, so compare with the last connect only.
            $this->assertTrue($this->fx->wp->get_option('hoolaha_api_key', '') === '', 'E8: after disconnect no key may remain.');
        }
    }

    protected function runs(): int
    {
        return 200;
    }

    protected function maxActions(): int
    {
        return 14;
    }
}
