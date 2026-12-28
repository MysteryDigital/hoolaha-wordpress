<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L13: admin notices are rare, for administrators only and on the right screens.
 * Stories: A1 (welcome only before a key), A5 (revoked key notice with reconnect action), D4 (no nagging prompts), E2.
 *
 * The plugin offers no dismiss control (the design says dismissal is not required), so there is no dismiss action
 * here: "never returns after dismissal" has nothing to act on. Notices are instead required to be state driven.
 */
final class NoticesLaw extends Law
{
    private const SCREENS = ['plugins', 'dashboard', 'edit-post', 'post', 'hoolaha', 'hoolaha-articles'];

    private Plugin_Fixture $fx;

    private string $key = '';

    private bool $has_key = false;

    private bool $revoked = false;

    private bool $outage = false;

    /** What the last probe saw: connected, unauthorized or unreachable. */
    private string $probed = 'none';

    private int $post_id = 0;

    /** @var array{string, string, string}|null screen, role, html of the last visit */
    private ?array $visit = null;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->add_article($brand, 'one', 'One');
        $this->fx->as_user('administrator');
        $this->post_id = $this->fx->create_post();
        $this->has_key = $this->revoked = $this->outage = false;
        $this->probed = 'none';
        $this->visit = null;
        $this->brand = $brand;
    }

    private string $brand = '';

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        return [
            $this->action('connect', [], function (): void {
                $this->fx->connect($this->key, $this->brand);
                $this->has_key = true;
                $this->probed = $this->probe_result();
            })->when(fn (): bool => ! $this->has_key),
            $this->action('disconnect', [], function (): void {
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_disconnect');
                $this->has_key = false;
                $this->probed = 'none';
            })->when(fn (): bool => $this->has_key),
            $this->action('revoke_or_restore', ['revoke' => Gen::bool()], function (bool $revoke): void {
                $revoke ? $this->fx->hoolaha->revoke_key($this->key) : $this->fx->hoolaha->restore_key($this->key);
                $this->revoked = $revoke;
                $this->recheck();
            }),
            $this->action('outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
                $this->outage = $on;
                $this->recheck();
            }),
            $this->action('visit', ['screen' => Gen::choice(self::SCREENS), 'role' => Gen::choice(['administrator', 'administrator', 'editor', 'author', 'contributor', 'subscriber'])], function (string $screen, string $role): void {
                $this->fx->as_user($role);
                $query = $screen === 'post' ? ['post' => $this->post_id] : [];
                $this->visit = [$screen, $role, $this->fx->visit_screen($screen, $query)];
                $this->fx->as_user('administrator');
            }),
        ];
    }

    private function probe_result(): string
    {
        return $this->outage ? 'unreachable' : ($this->revoked ? 'unauthorized' : 'connected');
    }

    private function recheck(): void
    {
        if (! $this->has_key) {
            return;
        }
        $this->fx->as_user('administrator');
        $this->fx->admin_post('hoolaha_check_connection');
        $this->probed = $this->probe_result();
    }

    protected function check(): void
    {
        $visit = $this->visit;
        $this->visit = null;
        if ($visit === null) {
            return;
        }
        [$screen, $role, $html] = $visit;
        $where = "on {$screen} as {$role}";
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        $notices = [];
        foreach ((new \DOMXPath($dom))->query('//div[contains(concat(" ", normalize-space(@class), " "), " notice ")]') as $node) {
            $notices[] = $node->textContent;
        }
        $welcome = array_filter($notices, static fn (string $t): bool => str_contains($t, 'Set up Hoolaha'));
        $revoked = array_filter($notices, static fn (string $t): bool => str_contains($t, 'Reconnect'));

        $this->assertLessThanOrEqual(1, count($notices), "D4: at most one prompt is on screen at a time ({$where}, saw " . count($notices) . ': ' . implode(' | ', $notices) . ').');

        if ($role !== 'administrator') {
            $this->assertSame([], array_values($welcome + $revoked), "E2/D4: only administrators see the plugin's prompts ({$where}).");
        }
        $admin = $role === 'administrator';

        // A1/D4: the welcome notice is a hint on the Plugins list for a site with no key, nowhere else.
        $this->assertSame(
            $admin && $screen === 'plugins' && ! $this->has_key,
            $welcome !== [],
            "A1/D4: the welcome notice shows to an administrator on the Plugins list exactly while no key is saved ({$where})."
        );

        // A5: the reconnect notice shows when the last probe said the key is refused, on the Posts list and the articles screen.
        $this->assertSame(
            $admin && in_array($screen, ['edit-post', 'hoolaha-articles'], true) && $this->has_key && $this->probed === 'unauthorized',
            $revoked !== [],
            "A5: the reconnect notice shows to an administrator exactly while the key is refused, on the Posts list or the articles screen ({$where})."
        );

        if (in_array($screen, ['dashboard', 'post'], true)) {
            $this->assertSame([], $notices, "D4: the plugin shows no notice outside its own screens, the Plugins list and the Posts list ({$where}).");
        }
    }

    protected function runs(): int
    {
        return 40;
    }

    protected function maxActions(): int
    {
        return 12;
    }
}
