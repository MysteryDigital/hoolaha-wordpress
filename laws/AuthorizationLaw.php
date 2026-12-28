<?php

declare(strict_types=1);

namespace Laws;

use Hoolaha\Data;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L03: every user x every state-changing operation x every nonce state, through the real admin-post
 * and options.php handlers. An operation changes state exactly when the user has the capability
 * AND the nonce is valid; otherwise nothing at all changes and a logged-in user is refused.
 *
 * Stories: D2 (capabilities), E2 (only administrators touch the key), E3 (nonce and capability on
 * every state change, no open REST or AJAX route), A4 (disconnect), E1 (key never shown to anyone).
 */
final class AuthorizationLaw extends Law
{
    private const ROLES = ['subscriber', 'contributor', 'copy_editor', 'author', 'editor', 'administrator', 'visitor'];

    /** Admin-post actions the plugin may register. Anything else is a state change this law does not exercise. */
    private const KNOWN_ADMIN_POST = ['admin_post_hoolaha_disconnect', 'admin_post_hoolaha_check_connection', 'admin_post_hoolaha_import_article', 'admin_post_hoolaha_bulk_import', 'admin_post_hoolaha_share_retry', 'admin_post_hoolaha_share_approve', 'admin_post_hoolaha_clear_log'];

    private Plugin_Fixture $fx;

    private string $brand;

    /** Keys ever saved, to scan every screen. @var list<string> */
    private array $keys = [];

    /** @var array<string, int> owner role => ID of a published post written by that role */
    private array $posts = [];

    private int $counter = 0;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $key = $this->fx->hoolaha->issue_key();
        $this->keys = [$key];
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->connect_channel($this->brand, 'x');
        $this->fx->connect($key, $this->brand);
        $this->fx->wp->update_option('hoolaha_share_settings', ['platforms' => ['x']]);
        foreach (['administrator', 'author', 'editor'] as $role) {
            $id = $this->fx->create_post(['post_author' => $this->fx->user($role), 'post_status' => 'draft']);
            $this->fx->publish_post($id);
            $this->posts[$role] = $id;
        }
        $this->settle();
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    /** Let the cron job share the published posts, as it would on a live site. */
    private function settle(): void
    {
        $this->fx->advance_clock(7200);
        $this->fx->run_due_cron();
    }

    private function login(string $role): void
    {
        $role === 'visitor' ? $this->fx->as_visitor() : $this->fx->as_user($role);
    }

    /** What WordPress grants to each stock role for these operations. */
    private function allowed(string $operation, string $role, ?string $owner = null): bool
    {
        return match ($operation) {
            'settings' => $role === 'administrator',
            'import' => in_array($role, ['contributor', 'copy_editor', 'author', 'editor', 'administrator'], true),
            'post' => in_array($role, ['copy_editor', 'editor', 'administrator'], true) || ($role === 'author' && $owner === 'author'),
            // Sharing again or approving needs publish_posts on top of edit_post: a role that edits but cannot publish is refused.
            'share' => $role !== 'copy_editor' && $this->allowed('post', $role, $owner),
            default => false,
        };
    }

    /** Everything an unauthorised request could have changed. @return array<string, mixed> */
    private function state(bool $with_posts = true): array
    {
        $posts = 0;
        foreach ($this->fx->wp->blog->meta as $keys) {
            $posts += isset($keys[Data::META_ARTICLE_SLUG]) ? 1 : 0;
        }
        return [
            'plugin' => $this->fx->snapshot(),
            'requests' => count($this->fx->hoolaha->requests),
            'imported' => $posts,
            'options' => $with_posts ? $this->fx->wp->blog->options : null,
            'posts' => $with_posts ? count($this->fx->wp->blog->posts) : null,
        ];
    }

    private function connection(): array
    {
        $stored = $this->fx->wp->get_option('hoolaha_connection', []);
        return is_array($stored) ? $stored : [];
    }

    private function has_key(): bool
    {
        return (string) $this->fx->wp->get_option('hoolaha_api_key') !== '';
    }

    /**
     * The common frame: act as $role, send the request, compare the state with what the rules say.
     *
     * @param callable(): \Laws\Support\Request_Result $send
     * @param callable(): void $assert_effect called when the operation is authorised and may take effect
     */
    private function operate(string $label, string $role, string $nonce, bool $capability, bool $effect_possible, callable $send, callable $assert_effect, bool $with_posts = true, bool $refusal = true): void
    {
        $this->login($role);
        $before = $this->state($with_posts);
        $result = $send();
        $authorised = $capability && $nonce === 'valid';
        if (! $authorised) {
            $this->assertSame($before, $this->state($with_posts), "D2/E2/E3: {$label} by {$role} with a {$nonce} nonce must change nothing (capability: " . ($capability ? 'yes' : 'no') . ').');
            if ($refusal && $role !== 'visitor') {
                $this->assertTrue($result->refused(), "E3: {$label} by {$role} with a {$nonce} nonce must be refused, not silently accepted.");
            }
            return;
        }
        $this->assertTrue($result->completed(), "D2: {$label} by {$role} with the right capability and a valid nonce must go through.");
        if ($effect_possible) {
            $assert_effect();
        }
    }

    protected function actions(): array
    {
        $roles = Gen::choice(self::ROLES);
        $nonces = Gen::choice(['valid', 'valid', 'valid', 'missing', 'stale', 'wrong_action', 'other_user', 'garbage']);

        return [
            $this->action('connect', ['role' => $roles, 'nonce' => $nonces], function (string $role, string $nonce): void {
                $key = $this->fx->hoolaha->issue_key();
                $this->keys[] = $key;
                $this->operate('saving a new API key', $role, $nonce, $this->allowed('settings', $role), true, function () use ($nonce, $key) {
                    return $this->fx->submit_settings(['hoolaha_api_key' => $key], $nonce);
                }, function () use ($key): void {
                    $this->assertSame($key, (string) $this->fx->wp->get_option('hoolaha_api_key'), 'E2: an administrator with a valid nonce can connect.');
                });
            }),
            $this->action('save_settings', ['role' => $roles, 'nonce' => $nonces], function (string $role, string $nonce): void {
                $brand = $this->fx->hoolaha->add_brand();
                $this->operate('saving a brand ID', $role, $nonce, $this->allowed('settings', $role), true, function () use ($nonce, $brand) {
                    return $this->fx->submit_settings(['hoolaha_brand_id' => $brand], $nonce);
                }, function () use ($brand): void {
                    $this->assertSame($brand, (string) $this->fx->wp->get_option('hoolaha_brand_id'), 'D2: an administrator with a valid nonce can change the settings.');
                    $this->brand = $brand;
                });
            }),
            $this->action('disconnect', ['role' => $roles, 'nonce' => $nonces], function (string $role, string $nonce): void {
                $this->operate('Disconnect', $role, $nonce, $this->allowed('settings', $role), true, fn () => $this->fx->admin_post('hoolaha_disconnect', [], $nonce), function (): void {
                    $this->assertSame('', (string) $this->fx->wp->get_option('hoolaha_api_key'), 'A4/E2: an administrator with a valid nonce can disconnect.');
                });
            }),
            $this->action('check_connection', ['role' => $roles, 'nonce' => $nonces], function (string $role, string $nonce): void {
                $requests = count($this->fx->hoolaha->requests);
                $keyed = $this->has_key();
                $this->operate('Check again', $role, $nonce, $this->allowed('settings', $role), true, fn () => $this->fx->admin_post('hoolaha_check_connection', [], $nonce), function () use ($requests, $keyed): void {
                    if ($keyed) {
                        $this->assertGreaterThan($requests, count($this->fx->hoolaha->requests), 'E2: an administrator with a valid nonce can check the connection (it asks Hoolaha).');
                    }
                });
            }),
            // F7: clearing the log needs manage_options and a nonce, and removes nothing but the log.
            $this->action('clear_log', ['role' => $roles, 'nonce' => $nonces], function (string $role, string $nonce): void {
                $this->fx->request('admin', fn () => \Hoolaha\Activity\Log::add('share', 'A line to clear.'), 1);
                $this->operate('Clear log', $role, $nonce, $this->allowed('settings', $role), true, fn () => $this->fx->admin_post('hoolaha_clear_log', [], $nonce), function (): void {
                    $this->assertNull($this->fx->snapshot()['options']['hoolaha_activity_log'] ?? null, 'F7: an administrator with a valid nonce can clear the log.');
                });
            }),
            $this->action('import', ['role' => $roles, 'nonce' => $nonces], function (string $role, string $nonce): void {
                $slug = 'article-' . ++$this->counter;
                $brand = (string) $this->fx->wp->get_option('hoolaha_brand_id');
                $this->fx->hoolaha->add_article($this->brand, $slug);
                $conn = $this->connection();
                $ready = $this->has_key() && ($conn['articles'] ?? '') === 'ok' && ($conn['state'] ?? 'none') !== 'none' && $brand === $this->brand;
                $before = $this->state()['imported'];
                $this->operate('Import', $role, $nonce, $this->allowed('import', $role), $ready, fn () => $this->fx->admin_post('hoolaha_import_article', ['slug' => $slug], $nonce), function () use ($before, $role): void {
                    $this->assertSame($before + 1, $this->state()['imported'], "D2: {$role} can import an article when connected with a valid nonce (edit_posts).");
                });
            }),
            $this->action('bulk_import', ['role' => $roles, 'nonce' => $nonces], function (string $role, string $nonce): void {
                $slug = 'article-' . ++$this->counter;
                $brand = (string) $this->fx->wp->get_option('hoolaha_brand_id');
                $this->fx->hoolaha->add_article($this->brand, $slug);
                $conn = $this->connection();
                $ready = $this->has_key() && ($conn['articles'] ?? '') === 'ok' && ($conn['state'] ?? 'none') !== 'none' && $brand === $this->brand;
                $before = $this->state()['imported'];
                $this->operate('Bulk import', $role, $nonce, $this->allowed('import', $role), $ready, fn () => $this->fx->admin_post('hoolaha_bulk_import', ['slugs' => [$slug]], $nonce), function () use ($before, $role): void {
                    $this->assertSame($before + 1, $this->state()['imported'], "D2: {$role} can bulk import an article when connected with a valid nonce (edit_posts).");
                });
            }),
            $this->action('share_retry', ['role' => $roles, 'owner' => Gen::choice(['administrator', 'author', 'editor']), 'nonce' => $nonces], function (string $role, string $owner, string $nonce): void {
                $post = $this->posts[$owner];
                $rev = $this->fx->wp->get_post_meta($post, Data::META_SHARE_REV, true);
                $result = $this->fx->wp->get_post_meta($post, Data::META_SHARE_RESULT, true);
                $conn = $this->connection();
                $ready = is_array($result) && ($result['status'] ?? '') === 'posted' && $this->has_key() && ($conn['share'] ?? 'unknown') !== 'denied' && ($conn['state'] ?? 'none') !== 'none';
                $this->operate("Share again on a post by {$owner}", $role, $nonce, $this->allowed('share', $role, $owner), $ready, fn () => $this->fx->admin_post('hoolaha_share_retry', ['post_id' => $post], $nonce), function () use ($post, $rev): void {
                    $this->assertNotSame($rev, $this->fx->wp->get_post_meta($post, Data::META_SHARE_REV, true), 'D2: an author for their own post, or an editor, can share again with a valid nonce.');
                });
            }),
            $this->action('share_approve', ['role' => $roles, 'owner' => Gen::choice(['administrator', 'author', 'editor']), 'nonce' => $nonces], function (string $role, string $owner, string $nonce): void {
                // A post published while the site requires approval waits for it; the switch goes back so other actions are not affected.
                $settings = (array) $this->fx->wp->get_option('hoolaha_share_settings');
                $this->fx->wp->update_option('hoolaha_share_settings', ['require_approval' => true] + $settings);
                $post = $this->fx->create_post(['post_author' => $this->fx->user($owner), 'post_status' => 'draft']);
                $this->fx->publish_post($post);
                $this->fx->wp->update_option('hoolaha_share_settings', $settings);
                $result = $this->fx->wp->get_post_meta($post, Data::META_SHARE_RESULT, true);
                $conn = $this->connection();
                $ready = is_array($result) && ($result['status'] ?? '') === 'awaiting_approval' && $this->has_key() && ($conn['share'] ?? 'unknown') !== 'denied' && ($conn['state'] ?? 'none') !== 'none';
                $this->operate("Approve a share on a post by {$owner}", $role, $nonce, $this->allowed('share', $role, $owner), $ready, fn () => $this->fx->admin_post('hoolaha_share_approve', ['post_id' => $post], $nonce, 'hoolaha_share_approve_' . $post), function () use ($post): void {
                    $this->assertSame('scheduled', ((array) $this->fx->wp->get_post_meta($post, Data::META_SHARE_RESULT, true))['status'] ?? null, 'C10: an author for their own post, or an editor, can approve a waiting share with a valid nonce.');
                });
            }),
            $this->action('save_share_choices', ['role' => $roles, 'owner' => Gen::choice(['administrator', 'author', 'editor']), 'nonce' => $nonces], function (string $role, string $owner, string $nonce): void {
                $post = $this->posts[$owner];
                $caption = 'Caption ' . ++$this->counter;
                // Core saves the post itself when its own nonce is fine, so only the plugin's data and traffic are compared.
                $this->operate("Saving the share box of a post by {$owner}", $role, $nonce, $this->allowed('post', $role, $owner), true, function () use ($post, $caption, $nonce) {
                    return $this->fx->editor_save($post, ['hoolaha_share_enabled' => '1', 'hoolaha_share_caption' => $caption], 'valid', $nonce);
                }, function () use ($post, $caption): void {
                    $this->assertSame($caption, $this->fx->wp->get_post_meta($post, Data::META_SHARE_CAPTION, true), 'D2: someone who can edit the post saves its share choices with a valid nonce.');
                }, false, false); // A meta box ignores a bad nonce quietly, as core's save_post handlers do.
            }),
            $this->action('save_share_choices_without_core_check', ['role' => $roles, 'owner' => Gen::choice(['administrator', 'author', 'editor']), 'nonce' => $nonces], function (string $role, string $owner, string $nonce): void {
                $post = $this->posts[$owner];
                $caption = 'Raw ' . ++$this->counter;
                $this->operate("A save_post (not from the editor form) on a post by {$owner}", $role, $nonce, $this->allowed('post', $role, $owner), true, fn () => $this->fx->raw_save_post($post, ['hoolaha_share_enabled' => '1', 'hoolaha_share_caption' => $caption], $nonce), function () use ($post, $caption): void {
                    $this->assertSame($caption, $this->fx->wp->get_post_meta($post, Data::META_SHARE_CAPTION, true), 'D2: someone who can edit the post saves its share choices with a valid nonce.');
                }, false, false);
            }),
            $this->action('open_screen', ['role' => $roles, 'screen' => Gen::choice(['hoolaha', 'hoolaha-articles', 'dashboard', 'plugins', 'edit-post', 'post'])], function (string $role, string $screen): void {
                $this->login($role);
                $before = $this->state();
                $query = $screen === 'post' ? ['post' => $this->posts['editor']] : [];
                $page = $this->fx->visit_screen($screen, $query);
                foreach ($this->keys as $key) {
                    $this->assertFalse(Plugin_Fixture::leaks($key, $page), "E1/E2: the API key must never be printed, not even for {$role} on {$screen}.");
                }
                $admin_only = $screen === 'hoolaha';
                $denied = ($admin_only && $role !== 'administrator') || ($screen === 'hoolaha-articles' && ! $this->allowed('import', $role));
                if ($denied) {
                    $this->assertNotNull($this->fx->last_died, "E2: {$role} must be refused on the {$screen} screen.");
                    $this->assertSame($before['plugin'], $this->state()['plugin'], 'E2: a refused screen changes nothing.');
                    $this->assertSame($before['requests'], $this->state()['requests'], 'E2: a refused screen sends nothing to Hoolaha.');
                    $this->fx->last_died = null;
                }
            }),
            $this->action('settle', [], function (): void {
                $this->settle();
            }),
            $this->action('restore_connection', [], function (): void {
                // An administrator reconnects, so later operations have something to act on.
                $key = $this->fx->hoolaha->issue_key();
                $this->keys[] = $key;
                $this->fx->connect($key, $this->brand);
            }),
        ];
    }

    protected function check(): void
    {
        // E3: no state change is reachable except through the handlers this law drives, and no handler is open to visitors.
        $tags = $this->fx->request('admin', fn (): array => $this->fx->wp->hooks->tags());
        foreach ($tags as $tag) {
            if (str_starts_with($tag, 'admin_post')) {
                $this->assertContains($tag, self::KNOWN_ADMIN_POST, "E3: new admin-post handler {$tag}: add it to AuthorizationLaw so its capability and nonce checks are exercised.");
            }
            $this->assertFalse(str_starts_with($tag, 'wp_ajax_'), "E3: AJAX handler {$tag}: extend AuthorizationLaw to cover it.");
        }
        $this->assertNotContains('rest_api_init', $tags, 'E3: a REST route needs a real permission callback: extend AuthorizationLaw to cover it.');

        // The key is stored once, in an option only administrators can reach, and not in anything a lower role can read.
        $stored = (string) $this->fx->wp->get_option('hoolaha_api_key');
        $this->assertTrue($stored === '' || in_array($stored, $this->keys, true), 'E2: the stored key is one an administrator saved.');
    }

    protected function runs(): int
    {
        return 80;
    }

    protected function maxActions(): int
    {
        return 14;
    }
}
