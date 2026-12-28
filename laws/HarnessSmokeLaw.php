<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * Template law and harness check: an administrator saves a valid key and the status becomes
 * connected; after the key is revoked upstream, "check again" turns it into invalid.
 *
 * Copy this file as the starting point of a new law. It also exercises the harness end to end:
 * settings form, nonces, admin-post, the fake server, the traffic log and screen output.
 */
final class HarnessSmokeLaw extends Law
{
    private Plugin_Fixture $fx;

    private string $key;

    private bool $saved = false;

    /** Whether upstream still accepts the key. */
    private bool $upstream_valid = true;

    /** True while the stored status may be older than upstream (revoked or restored, not yet checked). */
    private bool $stale = false;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->fx->as_user('administrator');
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        return [
            $this->action('save_key', [], function (): void {
                $this->fx->connect($this->key);
                $this->saved = true;
                $this->stale = false; // Saving the key probes at once.
            })->when(fn (): bool => ! $this->saved), // Saving the same value again stores nothing in WordPress, so nothing probes.
            $this->action('revoke_upstream', [], function (): void {
                $this->fx->hoolaha->revoke_key($this->key);
                $this->upstream_valid = false;
                $this->stale = true;
            }),
            $this->action('restore_upstream', [], function (): void {
                $this->fx->hoolaha->restore_key($this->key);
                $this->upstream_valid = true;
                $this->stale = true;
            }),
            $this->action('check_again', [], function (): void {
                $result = $this->fx->admin_post('hoolaha_check_connection');
                $this->assertTrue($result->completed(), 'Check again by an administrator with a valid nonce must end in a redirect.');
                $this->stale = false;
            })->when(fn (): bool => $this->saved),
            $this->action('open_settings', [], function (): void {
                $this->assertStringNotContainsString($this->key, $this->fx->visit_screen('hoolaha'), 'The settings page must never print the API key.');
            }),
            $this->action('wait', ['seconds' => Gen::int(1, 7200)], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
        ];
    }

    protected function check(): void
    {
        $snapshot = $this->fx->snapshot();

        // Before a key exists nothing may reach Hoolaha.
        if (! $this->saved) {
            $this->assertSame([], $this->fx->hoolaha->requests, 'No request may be sent before a key is saved.');
            $this->assertArrayNotHasKey('hoolaha_connection', $snapshot['options'], 'There is no connection state before a key is saved.');
            return;
        }

        $this->assertSame($this->key, (string) $this->fx->wp->get_option('hoolaha_api_key'), 'The saved key is kept as typed.');
        $this->assertNotContains('hoolaha_api_key', $this->fx->wp->autoloaded_options(), 'The key must not be an autoloaded option.');
        foreach ($this->fx->hoolaha->requests as $request) {
            $this->assertSame('Bearer ' . $this->key, $request->header('Authorization'), 'Every request carries exactly the saved key as a bearer token.');
        }
        if (! $this->stale) {
            $this->assertSame(
                $this->upstream_valid ? 'connected' : 'unauthorized',
                $snapshot['options']['hoolaha_connection']['state'] ?? null,
                'After a check the status must match what Hoolaha says about the key.'
            );
        }
    }

    protected function runs(): int
    {
        return 40;
    }

    protected function maxActions(): int
    {
        return 10;
    }
}
