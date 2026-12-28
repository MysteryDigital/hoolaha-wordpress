<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Fake_Hoolaha;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L12: every screen the plugin draws, in any state and with hostile data, stays safe, accessible and key-free.
 * Stories: A1, A7, D1, D3, D6, E1, E5, E10 (and E11/E12 output, see PrivacyDisclosureLaw for their existence).
 */
final class ScreenOutputLaw extends Law
{
    private Plugin_Fixture $fx;

    private string $key = '';

    private string $brand = '';

    private bool $connected = false;

    private bool $constant = false;

    private bool $stored = false;

    private int $articles = 0;

    private int $posts = 0;

    /** @var list<int> */
    private array $post_ids = [];

    /** @var list<array{string, string, string}> screen, role, html: rendered since the last check() */
    private array $seen = [];

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->fx->as_user('administrator');
        $this->key = $this->fx->hoolaha->issue_key();
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->connect_channel($this->brand, 'linkedin', Fake_Hoolaha::HOSTILE[0]);
        $this->connected = $this->constant = $this->stored = false;
        $this->articles = $this->posts = 0;
        $this->post_ids = $this->seen = [];
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        $screens = ['hoolaha', 'hoolaha-articles', 'plugins', 'dashboard', 'edit-post', 'post'];
        $roles = ['administrator', 'administrator', 'administrator', 'editor', 'author', 'subscriber'];

        return [
            $this->action('connect', [], function (): void {
                $this->fx->connect($this->key, $this->brand);
                $this->connected = true;
                // While the wp-config constant is on, the form saves no key, so after it goes off the site has none.
                $this->stored = ! $this->constant;
            })->when(fn (): bool => ! $this->connected),
            $this->action('use_key_constant', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->define_key_constant($on);
                $this->constant = $on;
            }),
            $this->action('add_article', ['title' => Gen::choice([...Fake_Hoolaha::HOSTILE, 'Plain title'])], function (string $title): void {
                $this->fx->hoolaha->add_article($this->brand, 'article-' . ++$this->articles, $title, "Body\n", Fake_Hoolaha::HOSTILE[1]);
            }),
            $this->action('hostile_upstream', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->hostile = $on;
            }),
            $this->action('revoke_or_restore', ['revoke' => Gen::bool()], function (bool $revoke): void {
                $revoke ? $this->fx->hoolaha->revoke_key($this->key) : $this->fx->hoolaha->restore_key($this->key);
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_check_connection');
            }),
            $this->action('outage', ['on' => Gen::bool()], function (bool $on): void {
                $this->fx->hoolaha->outage = $on;
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_check_connection');
            }),
            $this->action('import', ['n' => Gen::int(1, 3)], function (int $n): void {
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_import_article', ['slug' => 'article-' . $n]);
            }),
            $this->action('publish_with_share', ['title' => Gen::choice(Fake_Hoolaha::HOSTILE)], function (string $title): void {
                $id = $this->fx->create_post(['post_title' => $title, 'post_excerpt' => $title]);
                $this->fx->publish_post($id);
                $this->fx->run_due_cron();
                $this->post_ids[] = $id;
            }),
            $this->action('visit', ['screen' => Gen::choice($screens), 'role' => Gen::choice($roles), 'notice' => Gen::choice(['', 'checked', 'disconnected', 'locked', '<script>alert(1)</script>'])], function (string $screen, string $role, string $notice): void {
                $this->fx->as_user($role);
                $query = $notice === '' ? [] : ['hoolaha_notice' => $notice];
                if ($screen === 'post') {
                    if ($this->post_ids === []) {
                        $this->post_ids[] = $this->fx->create_post(['post_title' => Fake_Hoolaha::HOSTILE[1]]);
                    }
                    $query['post'] = $this->post_ids[0];
                }
                $this->seen[] = [$screen, $role, $this->fx->visit_screen($screen, $query)];
                $this->fx->as_user('administrator');
            }),
            $this->action('front', [], function (): void {
                $this->fx->as_visitor();
                $front = $this->fx->front_request($this->post_ids[0] ?? null);
                $this->assertSame('', trim($front['output']), 'D3: the plugin prints nothing on the public site (no tracking, no scripts).');
                $this->assertStringNotContainsString('<script', $front['content'] . $front['output'], 'D3: no script reaches the front end.');
                $this->assertFalse(Plugin_Fixture::leaks($this->key, $front['content'], $front['output']), 'E1: the key never reaches the front end.');
                $this->fx->as_user('administrator');
            }),
            $this->action('site_health_and_privacy', [], function (): void {
                $this->fx->as_user('administrator');
                $info = json_encode($this->fx->site_health_info()) . json_encode($this->fx->privacy_policy_content());
                $this->assertFalse(Plugin_Fixture::leaks($this->key, $info), 'E1/E11: the key never appears in Site Health data or privacy text.');
                $this->assertFalse(Plugin_Fixture::leaks(Fake_Hoolaha::CONSTANT_KEY, $info), 'E1/E11: the wp-config key never appears in Site Health data or privacy text.');
                foreach (Fake_Hoolaha::HOSTILE as $bad) {
                    if (str_contains($bad, '<')) {
                        $this->assertStringNotContainsString($bad, $info, 'E5: hostile markup is not copied into Site Health or privacy text.');
                    }
                }
            }),
        ];
    }

    protected function check(): void
    {
        $seen = $this->seen;
        $this->seen = [];
        $secrets = [$this->key, Fake_Hoolaha::CONSTANT_KEY];
        foreach ($seen as [$screen, $role, $html]) {
            $where = "{$screen} as {$role}";
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $html, "E1: the key is never printed on {$where}.");
            }
            $this->assertStringNotContainsString('<?php', $html, "E5: data is never output as code on {$where}.");
            foreach (Fake_Hoolaha::HOSTILE as $bad) {
                if (str_contains($bad, '<')) {
                    $this->assertStringNotContainsString($bad, $html, "E5/E10: raw markup from data must be escaped on {$where}.");
                }
            }
            $dom = $this->parse($html);
            if ($dom === null) {
                continue;
            }
            $xp = new \DOMXPath($dom);
            $this->assertSame(0, $xp->query('//script|//iframe|//object|//embed')->length, "E5: no script or frame element on {$where}.");
            foreach ($xp->query('//*') as $el) {
                foreach ($el->attributes as $attr) {
                    $this->assertFalse(str_starts_with(strtolower($attr->name), 'on'), "E5: no event handler attribute ({$attr->name}) on {$where}.");
                    if (in_array($attr->name, ['href', 'src', 'action'], true)) {
                        $this->assertDoesNotMatchRegularExpression('/^\s*(javascript|data):/i', $attr->value, "E5: no script URL on {$where}.");
                    }
                }
            }
            $this->assertAccessible($xp, $where);
            if ($screen === 'hoolaha' && $role === 'administrator' && $html !== '' && ! str_contains($html, 'not allowed')) {
                $this->assertSettingsPage($html, $xp);
            }
        }
    }

    private function assertAccessible(\DOMXPath $xp, string $where): void
    {
        foreach ($xp->query('//input[not(@type="hidden" or @type="submit" or @type="button" or @type="image")]|//textarea|//select') as $input) {
            $id = $input->getAttribute('id');
            $named = $input->hasAttribute('aria-label') || $input->hasAttribute('aria-labelledby')
                || ($id !== '' && $xp->query('//label[@for="' . $id . '"]')->length > 0)
                || $xp->query('ancestor::label', $input)->length > 0;
            $this->assertTrue($named, "D6: every input needs a label (input name=\"{$input->getAttribute('name')}\" on {$where}).");
        }
        foreach ($xp->query('//input[@type="submit" or @type="button"]') as $button) {
            $this->assertTrue($button->getAttribute('value') !== '' || $button->hasAttribute('aria-label'), "D6: every button has a name on {$where}.");
        }
    }

    private function assertSettingsPage(string $html, \DOMXPath $xp): void
    {
        $key_field = strpos($html, 'id="hoolaha_api_key"');
        if ($key_field !== false) {
            foreach (['What is sent to Hoolaha', '/terms', '/privacy'] as $needle) {
                $at = strpos($html, $needle);
                $this->assertTrue($at !== false && $at < $key_field, "D1: the disclosure ({$needle}) comes before the key field.");
            }
        }
        foreach ($xp->query('//a[contains(@href,"/register")]') as $link) {
            $this->assertSame('utm_source=wordpress-plugin', (string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), 'A1: the signup link carries only utm_source.');
            $this->assertSame('hoolaha.net', parse_url($link->getAttribute('href'), PHP_URL_HOST), 'A1: the signup link goes to Hoolaha.');
        }
        if (! $this->constant && ! $this->connected) {
            $this->assertNotSame(0, $xp->query('//a[contains(@href,"/register")]')->length, 'A1: the welcome screen has the "Create free Hoolaha account" link.');
        }
        $this->assertMatchesRegularExpression('/Deleting the plugin removes[^<]*API key[^<]*(settings|connection)|Deleting the plugin removes[^<]*(settings|connection)[^<]*API key/', $html, 'A7: the page says the key and settings are removed on uninstall.');
        $this->assertMatchesRegularExpression('/Deleting the plugin removes[^<]*(posts|content)[^<]*stay/', $html, 'A7: the page says posts and media stay.');
        if ($this->stored && ! $this->constant) {
            $status = $xp->query('//*[@role="status" or @role="alert" or @aria-live]//strong|//*[contains(@class,"notice")]//strong');
            $this->assertNotSame(0, $status->length, 'D6: the connection status text is in a live region so a screen reader announces it.');
        }
    }

    private function parse(string $html): ?\DOMDocument
    {
        if (trim($html) === '') {
            return null;
        }
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        return $dom;
    }

    protected function runs(): int
    {
        return 30;
    }

    protected function maxActions(): int
    {
        return 14;
    }
}
