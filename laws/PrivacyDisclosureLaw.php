<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Fake_Hoolaha;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L12 part for the stories that expose connection data to others: Site Health (E11) and the privacy policy text (E12).
 *
 * Skipped while those P2 stories are unbuilt (architecture doc: "Do not build them"). ScreenOutputLaw already
 * scans whatever these two hooks return for the key and for raw markup.
 */
final class PrivacyDisclosureLaw extends Law
{
    private Plugin_Fixture $fx;

    private string $key = '';

    private bool $connected = false;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $health = $this->fx->site_health_info();
        $privacy = $this->fx->privacy_policy_content();
        if ($health === [] && $privacy === []) {
            $this->fx->shutdown();
            $this->markTestSkipped('Stories E11 and E12 are not built: the plugin adds no Site Health entry (debug_information) and no privacy policy text (wp_add_privacy_policy_content).');
        }
        $this->key = $this->fx->hoolaha->issue_key();
        $this->fx->hoolaha->add_brand();
        $this->connected = false;
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        return [
            $this->action('connect', [], function (): void {
                $this->fx->connect($this->key);
                $this->connected = true;
            })->when(fn (): bool => ! $this->connected),
            $this->action('hostile', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->hostile = $on;
            }),
            $this->action('outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
            }),
            $this->action('read_info', [], function (): void {
                $this->fx->as_user('administrator');
                $health = json_encode($this->fx->site_health_info());
                $this->assertStringContainsString('Hoolaha', (string) $health, 'E11: Site Health has a Hoolaha entry.');
                $stripped = str_replace(substr($this->key, -4), '', $this->key);
                $this->assertStringNotContainsString($stripped, (string) $health, 'E11: Site Health shows at most the last four characters of the key.');
            }),
        ];
    }

    protected function check(): void
    {
        $text = implode(' ', $this->fx->privacy_policy_content());
        $this->assertStringContainsString('hoolaha.net', $text, 'E12: the privacy text names who receives the data.');
        foreach (['title', 'excerpt', 'link'] as $what) {
            $this->assertStringContainsStringIgnoringCase($what, $text, "E12: the privacy text says that the post {$what} is sent.");
        }
        foreach (Fake_Hoolaha::HOSTILE as $bad) {
            if (str_contains($bad, '<')) {
                $this->assertStringNotContainsString($bad, $text, 'E12: data from Hoolaha is never copied into the privacy text.');
            }
        }
    }
}
