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
 * Site Health shows the connection facts and the key only as its last four characters, flagged private so
 * "copy to clipboard" leaves it out. The privacy text names who gets what and says nothing is sent before connecting.
 * Neither read may call Hoolaha.
 */
final class PrivacyDisclosureLaw extends Law
{
    private Plugin_Fixture $fx;

    private string $key = '';

    private bool $connected = false;

    private bool $constant = false;

    private string $brand = '';

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->connected = $this->constant = false;
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        return [
            $this->action('connect', [], function (): void {
                $this->fx->connect($this->key, $this->brand);
                $this->connected = true;
            })->when(fn (): bool => ! $this->connected),
            $this->action('hostile', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->hostile = $on;
            }),
            $this->action('outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
            }),
            $this->action('use_key_constant', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->define_key_constant($on);
                $this->constant = $on;
            }),
            $this->action('read_info', [], function (): void {
                $this->fx->as_user('administrator');
                $before = count($this->fx->traffic());
                $info = $this->fx->site_health_info();
                $this->fx->privacy_policy_content();
                $this->assertCount($before, $this->fx->traffic(), 'E11/E12: reading Site Health or the privacy text must not call Hoolaha.');

                $this->assertArrayHasKey('hoolaha', $info, 'E11: Site Health has a Hoolaha section.');
                $fields = $info['hoolaha']['fields'];
                foreach (['state', 'brand', 'import', 'share', 'host', 'api_key'] as $name) {
                    $this->assertArrayHasKey($name, $fields, "E11: the Hoolaha section shows {$name}.");
                }
                $this->assertSame('hoolaha.net', $fields['host']['value'], 'E11: the base URL host is shown.');
                $this->assertTrue($fields['api_key']['private'] ?? false, 'E11: the key is flagged private so it is left out of the copied report.');
                if ($this->connected && ! $this->constant) {
                    $this->assertNotSame('', $fields['brand']['value'], 'E11: the brand ID is shown once set.');
                }

                $health = (string) json_encode($info);
                $this->assertMatchesRegularExpression('/^(\*{4}.{0,4}|Not set)$/', (string) $fields['api_key']['value'], 'E11: the key shows as stars and at most its last four characters.');
                foreach ([$this->key, Fake_Hoolaha::CONSTANT_KEY] as $key) {
                    $this->assertStringNotContainsString(substr($key, 0, -4), $health, 'E11: Site Health must not show more than the last four characters of the key.');
                }
            }),
        ];
    }

    protected function check(): void
    {
        $text = implode(' ', $this->fx->privacy_policy_content());
        $this->assertStringContainsString('hoolaha.net', $text, 'E12: the privacy text names who receives the data.');
        $this->assertStringContainsString('href="' . \Hoolaha\Urls::privacy() . '"', $text, 'E12: the privacy text links to the Hoolaha privacy policy.');
        $this->assertMatchesRegularExpression('/nothing is sent[^.]*until/i', $text, 'E12/E8: the privacy text says nothing is sent before a key is saved.');
        $this->assertStringContainsStringIgnoringCase('draft', $text, 'E12: the privacy text says drafts and private posts are not sent.');
        $this->assertMatchesRegularExpression('/automatic import[^.]*every hour/i', $text, 'E12/B8: the privacy text says that automatic import contacts Hoolaha every hour on its own.');
        $this->assertStringContainsStringIgnoringCase('visitors', $text, 'E12: the privacy text says no visitor data is sent.');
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
