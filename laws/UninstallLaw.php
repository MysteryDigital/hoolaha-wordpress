<?php

declare(strict_types=1);

namespace Laws;

use Hoolaha\Data;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L11 (story E15, A7): after any use of the plugin, uninstall.php removes everything listed in
 * Hoolaha\Data (and anything else the plugin named hoolaha), and touches nothing else.
 * Uninstalling is an action that ends the run, because the plugin is gone afterwards.
 */
final class UninstallLaw extends Law
{
    private Plugin_Fixture $fx;

    private string $key;

    private string $brand;

    private bool $connected = false;

    private bool $uninstalled = false;

    private int $serial = 0;

    /** @var list<string> */
    private array $slugs = [];

    /** @var list<int> */
    private array $drafts = [];

    /** @var array<string, mixed> options the plugin does not own, as set up front */
    private array $foreign_options = [];

    /** @var array<int, array<string, mixed>> */
    private array $foreign_meta = [];

    /** @var array<int, array<string, string>> post id => fields, taken right before uninstall */
    private array $posts_before = [];

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->connect_channel($this->brand, 'linkedin', '@site');
        $this->fx->as_user('administrator');
        $this->connected = false;
        $this->uninstalled = false;
        $this->serial = 0;
        $this->slugs = [];
        $this->drafts = [];
        $this->posts_before = [];

        // Things that belong to the site or to other plugins.
        $wp = $this->fx->wp;
        $wp->update_option('other_plugin_option', ['a' => 1, 'b' => 'two']);
        $wp->update_option('another_option', 'kept');
        $this->foreign_options = ['other_plugin_option' => $wp->get_option('other_plugin_option'), 'another_option' => $wp->get_option('another_option')];
        $this->fx->as_user('author');
        $own = $this->fx->create_post(['post_title' => 'Own post', 'post_status' => 'publish']);
        $this->fx->request('rest', function () use ($wp, $own): void {
            $wp->update_post_meta($own, 'other_plugin_meta', 'kept');
            $wp->update_post_meta($own, '_edit_lock', '123:1');
            $wp->update_post_meta($own, '_thumbnail_id', '77'); // Core keys on a post, such as the featured image, are not ours to delete.
            $wp->wp_schedule_single_event($wp->now + 86400, 'other_plugin_cron', [$own]);
        });
        $this->foreign_meta = [$own => ['other_plugin_meta' => 'kept', '_edit_lock' => '123:1', '_thumbnail_id' => '77']];
        $this->fx->as_user('administrator');
        $this->fx->run_due_cron(); // The publish above queued a share only after connecting, so nothing is pending yet.
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        $live = fn (): bool => ! $this->uninstalled;
        return [
            $this->action('connect', [], function (): void {
                $this->fx->connect($this->key, $this->brand);
                $this->connected = true;
            })->when(fn (): bool => ! $this->uninstalled && ! $this->connected),
            $this->action('set_defaults', ['disclosure' => Gen::bool(), 'status' => Gen::choice(['draft', 'pending']), 'platforms' => Gen::choice([[], ['linkedin'], ['linkedin', 'x']])], function (bool $disclosure, string $status, array $platforms): void {
                $this->fx->as_user('administrator');
                $import = ['status' => $status, 'disclosure_text' => 'AI helped', 'disclosure_position' => 'top'] + ($disclosure ? ['disclosure_enabled' => '1'] : []);
                $this->fx->submit_settings(['hoolaha_import_settings' => $import, 'hoolaha_share_settings' => ['platforms' => $platforms]]);
            })->when(fn (): bool => ! $this->uninstalled && $this->connected),
            $this->action('add_article', [], function (): void {
                $slug = 'article-' . ++$this->serial;
                $this->fx->hoolaha->add_article($this->brand, $slug, 'Title ' . $slug);
                $this->slugs[] = $slug;
            })->when($live),
            $this->action('import', ['pick' => Gen::int(0, 20), 'copy' => Gen::bool()], function (int $pick, bool $copy): void {
                $this->fx->as_user('editor');
                $this->fx->admin_post('hoolaha_import_article', ['slug' => $this->slugs[$pick % count($this->slugs)]] + ($copy ? ['copy' => '1'] : []));
            })->when(fn (): bool => ! $this->uninstalled && $this->slugs !== []),
            $this->action('upstream_edit', ['pick' => Gen::int(0, 20)], function (int $pick): void {
                $this->fx->hoolaha->republish($this->brand, $this->slugs[$pick % count($this->slugs)]);
            })->when(fn (): bool => ! $this->uninstalled && $this->slugs !== []),
            $this->action('write_and_publish', ['edit_options' => Gen::choice(['none', 'share_off', 'caption'])], function (string $edit_options): void {
                $this->fx->as_user('editor');
                $id = $this->fx->create_post(['post_title' => 'Draft ' . ++$this->serial]);
                $this->drafts[] = $id;
                $fields = match ($edit_options) {
                    'share_off' => [],
                    'caption' => ['hoolaha_share_enabled' => '1', 'hoolaha_share_platforms' => ['linkedin'], 'hoolaha_share_caption' => 'A caption'],
                    default => ['hoolaha_share_enabled' => '1', 'hoolaha_share_platforms' => ['linkedin']],
                };
                $this->fx->editor_save($id, $fields + ['post_status' => 'publish']);
            })->when($live),
            $this->action('wait_and_cron', ['seconds' => Gen::int(1, 7200)], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
                $this->fx->run_due_cron();
            })->when($live),
            $this->action('outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
            })->when($live),
            $this->action('revoke_and_check', [], function (): void {
                $this->fx->hoolaha->revoke_key($this->key);
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_check_connection');
            })->when(fn (): bool => ! $this->uninstalled && $this->connected),
            $this->action('open_screens', ['screen' => Gen::choice(['hoolaha', 'hoolaha-articles', 'plugins', 'dashboard'])], function (string $screen): void {
                $this->fx->as_user('administrator');
                $this->fx->visit_screen($screen);
            })->when($live),
            $this->action('disconnect', [], function (): void {
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_disconnect');
                $this->connected = false;
            })->when(fn (): bool => ! $this->uninstalled && $this->connected),
            $this->action('uninstall', [], function (): void {
                $this->fx->as_user('administrator');
                $this->posts_before = $this->posts();
                $this->fx->uninstall();
                $this->uninstalled = true;
            })->when($live),
        ];
    }

    /** @return array<int, array<string, string>> */
    private function posts(): array
    {
        $out = [];
        foreach ($this->fx->wp->blog->posts as $id => $post) {
            $out[$id] = ['title' => (string) $post->post_title, 'content' => (string) $post->post_content, 'status' => (string) $post->post_status, 'type' => (string) $post->post_type];
        }
        return $out;
    }

    /** @return list<string> the non-plugin events still in the cron table */
    private function foreign_cron(): array
    {
        return array_values(array_filter(array_column($this->fx->wp->cron_events(), 'hook'), static fn (string $h): bool => ! str_starts_with($h, 'hoolaha')));
    }

    protected function check(): void
    {
        $wp = $this->fx->wp;
        // At every step, not only after uninstall: the plugin never alters what is not its own.
        foreach ($this->foreign_options as $name => $value) {
            $this->assertSame($value, $wp->get_option($name), "E15: option {$name} does not belong to the plugin and must stay as it was.");
        }
        foreach ($this->foreign_meta as $post_id => $meta) {
            foreach ($meta as $key => $value) {
                $this->assertSame($value, $wp->get_post_meta($post_id, $key, true), "E15: meta {$key} of post {$post_id} does not belong to the plugin and must stay.");
            }
        }
        $this->assertContains('other_plugin_cron', $this->foreign_cron(), 'E15: the cron event of another plugin must stay.');

        if (! $this->uninstalled) {
            return;
        }
        $snapshot = $this->fx->snapshot();
        $this->assertSame([], $snapshot['options'], 'E15, A7: after uninstall no option listed in Hoolaha\Data may remain, found ' . implode(', ', array_keys($snapshot['options'])) . '.');
        $this->assertSame([], $snapshot['meta'], 'E15, A7: after uninstall no post meta listed in Hoolaha\Data may remain (key, imported-post and share-log meta).');
        $this->assertSame([], $snapshot['cron'], 'E15, A7: after uninstall no scheduled share event may remain.');
        $this->assertSame(['options' => [], 'meta' => [], 'cron' => []], $this->fx->unlisted_data(), 'E15: after uninstall nothing named hoolaha (transients, locks, unlisted meta or cron) may remain.');
        $this->assertSame($this->posts_before, $this->posts(), 'E15: imported posts and all other content must stay exactly as they were after uninstall.');
        $this->assertNotContains('hoolaha_api_key', array_keys($wp->blog->options), 'E15: the API key must be gone after uninstall.');
    }

    protected function runs(): int
    {
        return 150;
    }

    protected function maxActions(): int
    {
        return 12;
    }
}
