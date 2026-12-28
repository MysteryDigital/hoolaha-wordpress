<?php

declare(strict_types=1);

namespace Laws;

use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Client;
use Hoolaha\Api\Publish_Client;
use Hoolaha\Api\Wp_Transport;
use Hoolaha\Connection\Credentials;
use Laws\Support\Fake_Hoolaha;
use Laws\Support\Http_Request;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L02: whatever reaches the transport and the two API clients (paths, headers, ids, idempotency
 * keys, upstream answers), every request stays on the fixed host over HTTPS with the bearer key,
 * and no message shown to a user carries the key or what Hoolaha said.
 *
 * Stories: E4 (fixed host, HTTPS, timeout, certificate checks, a pasted value cannot redirect calls),
 * E10 (generic error text, no key or raw response, detail only in the debug log), E1 (key never in
 * messages), E8 (no key, no call), C-side idempotency key guard, and the readme hosts (E4).
 */
final class TransportBoundaryLaw extends Law
{
    private Plugin_Fixture $fx;

    private string $brand;

    /** Keys the law has ever made current, to scan messages and logs. @var list<string> */
    private array $keys = [];

    private bool $base_const = false;

    private bool $key_const = false;

    /** One of: normal, outage, delay, malformed, wrong_shape, oversize, rate_limit, suspended, status:<n>. */
    private string $mode = 'normal';

    private bool $hostile = false;

    private int $verified = 0;

    /** What a user could have been shown. @var list<string> */
    private array $messages = [];

    private int $counter = 0;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $key = $this->fx->hoolaha->issue_key();
        $this->keys = [$key, Fake_Hoolaha::CONSTANT_KEY];
        $this->brand = $this->fx->hoolaha->add_brand();
        $this->fx->hoolaha->add_article($this->brand, 'one');
        $this->fx->debug_log(true);
        $this->fx->connect($key);
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    private function effective_key(): string
    {
        return $this->key_const ? Fake_Hoolaha::CONSTANT_KEY : (string) $this->fx->wp->get_option('hoolaha_api_key');
    }

    private function key_valid(): bool
    {
        $record = $this->fx->hoolaha->keys[$this->effective_key()] ?? null;
        return $record !== null && ! $record['revoked'];
    }

    /**
     * Run plugin code as one request. Returns [result, exception, number of requests it sent].
     *
     * @return array{0: mixed, 1: ?Api_Exception, 2: int}
     */
    private function call(callable $fn): array
    {
        $before = count($this->fx->traffic());
        $out = $this->fx->request('admin', function () use ($fn): array {
            $transport = new Wp_Transport(new Credentials());
            try {
                return [$fn($transport, new Articles_Client($transport), new Publish_Client($transport)), null];
            } catch (Api_Exception $e) {
                return [null, $e];
            }
        });
        if ($out[1] !== null) {
            $this->messages[] = $out[1]->user_message();
            $this->messages[] = $out[1]->getMessage();
            $this->assertNotSame('', $out[1]->user_message(), 'E10: every failure has a message for the user.');
        }
        return [$out[0], $out[1], count($this->fx->traffic()) - $before];
    }

    /** Status of a request that was sent and answered, from upstream's point of view: the reason the plugin must report, or null for success or "do not assert". */
    private function expected_reason(bool $typed_shape_call): ?string
    {
        if ($this->mode === 'outage' || $this->mode === 'delay') {
            return Api_Exception::UNREACHABLE;
        }
        if ($this->mode === 'quota') {
            return Api_Exception::QUOTA_EXCEEDED; // A 429 with a code is a plan limit, not a per-IP limit.
        }
        if ($this->mode === 'rate_limit') {
            return Api_Exception::RATE_LIMITED;
        }
        if (str_starts_with($this->mode, 'status:')) {
            return Api_Exception::from_response((int) substr($this->mode, 7), '')->reason();
        }
        if (! $this->key_valid()) {
            return Api_Exception::UNAUTHORIZED;
        }
        return match (true) {
            $this->mode === 'suspended' => Api_Exception::FORBIDDEN_SCOPE,
            $this->mode === 'malformed' => Api_Exception::INVALID_RESPONSE,
            $this->mode === 'wrong_shape' && $typed_shape_call => Api_Exception::INVALID_RESPONSE,
            default => null,
        };
    }

    /** @param array{0: mixed, 1: ?Api_Exception, 2: int} $outcome */
    private function assert_outcome(array $outcome, string $what, bool $typed, bool $expect_success_when_normal): void
    {
        [, $e, $sent] = $outcome;
        $this->assertSame(1, $sent, "E4: {$what} must send exactly one request when it is well formed.");
        $reason = $this->expected_reason($typed);
        if ($reason !== null) {
            $this->assertNotNull($e, "E10: {$what} must fail while Hoolaha answers with mode {$this->mode}.");
            $this->assertSame($reason, $e->reason(), "E10: mode {$this->mode} must be reported as {$reason} by {$what}.");
        } elseif ($expect_success_when_normal) {
            $this->assertNull($e, "{$what} must succeed against a healthy Hoolaha (mode {$this->mode}), got " . ($e?->reason() ?? ''));
        }
    }

    private function refused(array $outcome, string $reason, string $what): void
    {
        $this->assertNotNull($outcome[1], "E4: {$what} must be refused before anything is sent.");
        $this->assertSame($reason, $outcome[1]->reason(), "E4: {$what} must be refused as {$reason}.");
        $this->assertSame(0, $outcome[2], "E4/E8: {$what} must not reach the network.");
    }

    protected function actions(): array
    {
        $uuid = fn (): string => $this->brand;
        $hostile_uuid = ['attacker.test', 'http://attacker.test/', '../../x', '', 'not-a-uuid', '{brand}/../../x', "123e4567-e89b-12d3-a456-426614174000/../x", 'ZZZZZZZZ-ZZZZ-ZZZZ-ZZZZ-ZZZZZZZZZZZZ', '123e4567-e89b-12d3-a456-426614174000 ', '@attacker.test'];
        $slugs = ['one', 'missing', '../../articlefactory/quota', 'a/b', '%2e%2e', '..', 'x?y=1', 'x#y', '', '日本語', 'a b', '//attacker.test/x', '@attacker.test', "x\r\ny", str_repeat('s', 3000), '0'];
        $paths = ['/api/articlefactory/quota', '/api/publish/v1/channels', '/public/articlefactory/brands/x/index.json', '//attacker.test/x', 'attacker.test/x', '', '/', '@attacker.test', ':443/x', '\\\\attacker.test', '/../x', 'https://attacker.test/', '/?x=1#y', '/' . str_repeat('a', 5000), '.attacker.test', ' /x', '///x', '/\\attacker.test'];
        $headers = [[], ['Authorization' => 'Bearer attacker'], ['authorization' => 'Bearer attacker'], ['AUTHORIZATION' => 'Bearer attacker'], ['Idempotency-Key' => 'k-1'], ['Accept' => 'text/html'], ['Content-Type' => 'text/plain']];
        $methods = ['GET', 'POST', 'get', 'post', 'DELETE', 'PUT', '', 'GET ', 'PATCH', 'TRACE', "GET\r\nX: y"];
        $bodies = [null, [], ['a' => 1], ['nested' => ['a' => ['b' => [1, 2, 3]]], 'text' => '<script>x</script>'], ['big' => str_repeat('x', 20000)]];
        $idempotency = ['abc-123', str_repeat('k', 128), str_repeat('k', 129), '', ' ', "k\r\nX-Evil: 1", "k\n", 'ключ', "tab\tkey", '~', "\x7f", 'a b c', "\0", '"quoted"', str_repeat('é', 70)];

        return [
            $this->action('transport', [
                'method' => Gen::choice($methods),
                'path' => Gen::choice($paths),
                'headers' => Gen::choice($headers),
                'body' => Gen::choice($bodies),
            ], function (string $method, string $path, array $headers, ?array $body): void {
                $outcome = $this->call(fn (Wp_Transport $t) => $t->request($method, $path, $body, $headers));
                if ($this->effective_key() === '') {
                    $this->refused($outcome, Api_Exception::UNAUTHORIZED, 'a call without a key');
                } elseif (! in_array(strtoupper($method), ['GET', 'POST'], true)) {
                    $this->refused($outcome, Api_Exception::REJECTED, "method {$method}");
                } elseif (1 !== preg_match('#^/(?!/)#', $path)) {
                    $this->refused($outcome, Api_Exception::REJECTED, 'a path that does not start with one slash (' . substr($path, 0, 40) . ')');
                } else {
                    $this->assertSame(1, $outcome[2], 'E4: a well-formed call sends exactly one request.');
                }
            })->when(fn (): bool => ! $this->base_const),
            $this->action('list_articles', ['brand' => Gen::choice(array_merge(['{brand}'], $hostile_uuid))], function (string $brand) use ($uuid): void {
                $brand = $brand === '{brand}' ? $uuid() : $brand;
                $outcome = $this->call(fn ($t, Articles_Client $a) => $a->list_articles($brand));
                if (! self::is_uuid($brand)) {
                    $this->refused($outcome, Api_Exception::NOT_FOUND, 'a brand ID that is not a UUID (' . substr($brand, 0, 40) . ')');
                } elseif ($this->effective_key() === '') {
                    $this->refused($outcome, Api_Exception::UNAUTHORIZED, 'listing articles without a key');
                } else {
                    $this->assert_outcome($outcome, 'listing articles', true, true);
                    if ($outcome[1] === null) {
                        foreach ($outcome[0] as $item) {
                            $this->assertIsString($item['slug'], 'A list of articles holds slugs.');
                            $this->assertIsString($item['title'], 'A list of articles holds titles.');
                        }
                    }
                }
            })->when(fn (): bool => ! $this->base_const),
            $this->action('get_article', ['brand' => Gen::choice(array_merge(['{brand}'], $hostile_uuid)), 'slug' => Gen::choice($slugs)], function (string $brand, string $slug) use ($uuid): void {
                $brand = $brand === '{brand}' ? $uuid() : $brand;
                $outcome = $this->call(fn ($t, Articles_Client $a) => $a->get_article($brand, $slug));
                if ($slug === '') {
                    $this->refused($outcome, Api_Exception::NOT_FOUND, 'an empty slug');
                } elseif (! self::is_uuid($brand)) {
                    $this->refused($outcome, Api_Exception::NOT_FOUND, 'a brand ID that is not a UUID');
                } elseif ($this->effective_key() === '') {
                    $this->refused($outcome, Api_Exception::UNAUTHORIZED, 'fetching an article without a key');
                } else {
                    $this->assertSame(1, $outcome[2], 'E4: one article fetch is one request.');
                    $request = $this->fx->traffic()[count($this->fx->traffic()) - 1];
                    $this->assertSame('/api/public/articlefactory/brands/' . $brand . '/articles/' . rawurlencode($slug) . '.md', $request->path, 'E4: a slug is one encoded path segment and cannot change the route or the host.');
                    $this->assertSame('', $request->query, 'E4: a slug cannot add a query string.');
                }
            })->when(fn (): bool => ! $this->base_const),
            $this->action('get_quota', [], function (): void {
                $outcome = $this->call(fn ($t, Articles_Client $a) => $a->get_quota());
                $this->effective_key() === ''
                    ? $this->refused($outcome, Api_Exception::UNAUTHORIZED, 'reading the quota without a key')
                    : $this->assert_outcome($outcome, 'reading the quota', true, true);
            })->when(fn (): bool => ! $this->base_const),
            $this->action('list_channels', [], function (): void {
                $outcome = $this->call(fn ($t, $a, Publish_Client $p) => $p->list_channels());
                $this->effective_key() === ''
                    ? $this->refused($outcome, Api_Exception::UNAUTHORIZED, 'listing channels without a key')
                    : $this->assert_outcome($outcome, 'listing channels', true, true);
            })->when(fn (): bool => ! $this->base_const),
            $this->action('submit_post', [
                'idempotency' => Gen::choice($idempotency),
                'brand' => Gen::choice(array_merge(['{brand}'], $hostile_uuid)),
                'text' => Gen::choice(['A post', '', '   ', '<script>alert(1)</script>', str_repeat('t', 5000), "line\nbreak"]),
                'platforms' => Gen::choice([['x'], ['linkedin', 'x'], [], ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k'], ['../../x']]),
                'language' => Gen::choice([null, 'en', 'fr']),
            ], function (string $idempotency, string $brand, string $text, array $platforms, ?string $language) use ($uuid): void {
                $brand = $brand === '{brand}' ? $uuid() : $brand;
                $outcome = $this->call(fn ($t, $a, Publish_Client $p) => $p->submit_post($idempotency, $brand, $text, $platforms, $language));
                $key_ok = 1 === preg_match('/^[\x20-\x7e]{1,128}$/', $idempotency);
                if (! $key_ok) {
                    $this->assertSame(0, $outcome[2], 'E4: a malformed idempotency key must be refused before sending (' . json_encode($idempotency) . ').');
                    $this->assertNotNull($outcome[1], 'E4: a malformed idempotency key must be refused.');
                } elseif ($outcome[2] > 0) {
                    $sent = $this->fx->traffic()[count($this->fx->traffic()) - 1];
                    $this->assertSame($idempotency, $sent->header('Idempotency-Key'), 'The idempotency key is sent exactly as given.');
                    $this->assertSame('POST', $sent->method, 'A post is submitted with POST.');
                }
            }),
            $this->action('get_post', ['id' => Gen::choice(['p-1', '', '../../channels', 'a/b', '%2e', 'x?y=1', "x\r\ny", '日本', '@attacker.test', str_repeat('i', 3000)])], function (string $id): void {
                $outcome = $this->call(fn ($t, $a, Publish_Client $p) => $p->get_post($id));
                if ($id === '') {
                    $this->refused($outcome, Api_Exception::NOT_FOUND, 'an empty post ID');
                } elseif ($outcome[2] > 0) {
                    $request = $this->fx->traffic()[count($this->fx->traffic()) - 1];
                    $this->assertSame('/api/api/publish/v1/posts/' . rawurlencode($id), $request->path, 'E4: a post ID is one encoded path segment.');
                    $this->assertSame('', $request->query, 'E4: a post ID cannot add a query string.');
                }
            }),
            $this->action('upstream', ['mode' => Gen::choice(['normal', 'normal', 'outage', 'delay', 'malformed', 'wrong_shape', 'oversize', 'rate_limit', 'suspended', 'status:400', 'status:401', 'status:403', 'status:404', 'status:409', 'status:422', 'status:429', 'status:500', 'status:502', 'status:503', 'quota']), 'hostile' => Gen::bool()], function (string $mode, bool $hostile): void {
                $h = $this->fx->hoolaha;
                $h->clear_scripted();
                if ($mode === 'quota') {
                    $h->fail_next(429, 'publish_quota_exceeded', 500);
                }
                $h->outage = $mode === 'outage';
                $h->delay = $mode === 'delay' ? 30.0 : 0.0;
                $h->malformed_json = $mode === 'malformed';
                $h->wrong_shape = $mode === 'wrong_shape';
                $h->oversize = $mode === 'oversize' ? 6 * 1024 * 1024 : 0;
                $h->rate_limit_next = $mode === 'rate_limit' ? 100000 : 0;
                $h->suspended = $mode === 'suspended';
                $h->force_status = str_starts_with($mode, 'status:') ? (int) substr($mode, 7) : null;
                $h->hostile = $hostile;
                $this->mode = $mode;
                $this->hostile = $hostile;
            }),
            $this->action('call_over_http_base', [], function (): void {
                // The staging override in wp-config.php is plain http here: the key must never be sent over it (E4).
                $outcome = $this->call(fn (Wp_Transport $t) => $t->request('GET', '/api/articlefactory/quota'));
                $this->refused($outcome, Api_Exception::REJECTED, 'a call whose configured base URL is not https');
            })->when(fn (): bool => $this->base_const && $this->effective_key() !== ''),
            $this->action('toggle_base_url_constant', [], function (): void {
                $this->base_const = ! $this->base_const;
                $this->fx->define_base_url_constant($this->base_const);
            }),
            $this->action('toggle_key_constant', [], function (): void {
                $this->key_const = ! $this->key_const;
                $this->fx->define_key_constant($this->key_const);
            }),
            $this->action('rotate_key', [], function (): void {
                $key = $this->fx->hoolaha->issue_key();
                $this->keys[] = $key;
                $this->fx->connect($key);
            }),
            $this->action('disconnect', [], function (): void {
                $this->fx->as_user('administrator');
                $this->fx->admin_post('hoolaha_disconnect');
            }),
            $this->action('paste_hostile_value', ['field' => Gen::choice(['brand', 'key']), 'value' => Gen::choice(['http://evil.example/', 'https://evil.example/api', '//evil.example', 'evil.example', '@evil.example', 'hoolaha.net@evil.example', "k\r\nHost: evil.example", '../../x', '<script>alert(1)</script>', '123e4567-e89b-12d3-a456-426614174000/../../x', 'hk_paste_' . 'a'])], function (string $field, string $value): void {
                $this->fx->as_user('administrator');
                $value = $value === 'hk_paste_a' ? 'hk_paste_' . ++$this->counter : $value;
                $result = $this->fx->submit_settings($field === 'brand' ? ['hoolaha_brand_id' => $value] : ['hoolaha_api_key' => $value]);
                $this->assertTrue($result->completed(), 'An administrator saves settings with a valid nonce.');
                $this->messages[] = $result->output . (string) $result->redirect;
                $stored = (string) $this->fx->wp->get_option('hoolaha_api_key');
                if ($stored !== '' && ! in_array($stored, $this->keys, true)) {
                    $this->keys[] = $stored;
                }
            }),
            $this->action('wait', ['seconds' => Gen::int(1, 3600)], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
        ];
    }

    protected function check(): void
    {
        $expected_host = $this->base_const ? 'staging.hoolaha.example' : 'hoolaha.net';
        $traffic = $this->fx->traffic();
        $key = $this->effective_key();

        foreach (array_slice($traffic, $this->verified) as $request) {
            $this->assert_request($request, $expected_host, $key);
        }
        $this->verified = count($traffic);

        // E10: nothing a user can read repeats the key or what Hoolaha said.
        $forbidden = array_merge($this->keys, ['Bearer', 'forced', 'rate limit exceeded', 'account suspended', 'tenant_suspended', 'publishing_disabled', 'idempotency_key_reuse'], Fake_Hoolaha::HOSTILE);
        $log = $this->fx->wp->log_text();
        foreach ($forbidden as $needle) {
            foreach ($this->messages as $message) {
                $this->assertFalse(str_contains($message, $needle), 'E10: a message shown to a user must not contain ' . json_encode($needle) . ': ' . substr($message, 0, 120));
            }
            if ($needle !== 'Bearer' && ! in_array($needle, Fake_Hoolaha::HOSTILE, true) && ! in_array($needle, $this->keys, true)) {
                continue;
            }
            $this->assertFalse(str_contains($log, $needle), 'E10/E1: the debug log must not contain ' . json_encode($needle) . '.');
        }
        foreach (explode("\n", $log) as $line) {
            $this->assertMatchesRegularExpression('/^(|Hoolaha API [A-Z]+ \S* -> \d+ [a-z0-9_-]*)$/', $line, 'E10: a log line holds only method, path, status and the error code.');
        }

        // E4: the host written in readme.txt is the host the plugin can reach without a developer constant.
        $readme = (string) file_get_contents(dirname(__DIR__) . '/readme.txt');
        preg_match_all('#https?://([a-z0-9.-]+)#i', $readme, $m);
        $listed = array_unique(array_map('strtolower', $m[1]));
        foreach ($this->fx->traffic() as $request) {
            if ($request->host !== 'staging.hoolaha.example') {
                $this->assertContains($request->host, $listed, 'E4: readme.txt (External services) must list every host the plugin calls.');
            }
        }
        $this->assertContains('hoolaha.net', $listed, 'E4: readme.txt names the Hoolaha host.');
        if (! $this->base_const) {
            $this->assertSame('https://hoolaha.net/api', \Hoolaha\Urls::api_base(), 'E4: the default API base is the fixed HTTPS host.');
        }
    }

    private function assert_request(Http_Request $request, string $expected_host, string $key): void
    {
        $this->assertSame('sent', $request->outcome, 'E4: WordPress itself refused or could not reach this URL: ' . $request->url);
        $this->assertSame($expected_host, $request->host, 'E4: every request goes to the fixed Hoolaha host, never to one taken from input: ' . $request->url);
        $this->assertSame('https', $request->scheme, 'E4: every request uses HTTPS.');
        $this->assertSame(443, $request->port, 'E4: no custom port.');
        $this->assertMatchesRegularExpression('#^https://' . preg_quote($expected_host, '#') . '/api/[^\s\x00-\x1f\\\\@]*$#', $request->url, 'E4: the URL is the fixed base plus a path, with no credentials, spaces or control characters: ' . substr($request->url, 0, 100));
        $this->assertDoesNotMatchRegularExpression('#^/api//#', $request->path, 'E4: the path extends the base with exactly one slash.');
        $this->assertContains($request->method, ['GET', 'POST'], 'The plugin only reads and posts.');
        $args = $request->args;
        $this->assertTrue($args['sslverify'] ?? false, 'E4: certificate checks stay on.');
        $this->assertTrue($args['reject_unsafe_urls'] ?? false, 'E4: unsafe URLs are rejected by WordPress.');
        $this->assertSame(0, (int) ($args['redirection'] ?? -1), 'E4: an API call never follows a redirect to another host.');
        $this->assertGreaterThan(0, (float) $args['timeout'], 'E4: a call has a timeout.');
        $this->assertLessThanOrEqual(30, (float) $args['timeout'], 'E4: the timeout is short.');
        $this->assertGreaterThan(0, (int) ($args['limit_response_size'] ?? 0), 'E4: the response size is limited.');
        $this->assertLessThanOrEqual(5 * 1048576, (int) $args['limit_response_size'], 'E4: the response size limit is at most 5 MB.');

        // The bearer header is the saved key, once, whatever a caller passed.
        $auth = [];
        foreach ($request->headers as $name => $value) {
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $name . $value, 'E4: no header may contain a line break.');
            if (strcasecmp($name, 'Authorization') === 0) {
                $auth[] = $value;
            }
        }
        $this->assertSame(['Bearer ' . $key], $auth, 'E4/E1: exactly one Authorization header, the bearer of the saved key, which no caller can replace or duplicate.');
    }

    /** UUID test as WordPress does it, so the law does not ask the code under test what it must refuse. */
    private static function is_uuid(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }

    protected function runs(): int
    {
        return 100;
    }

    protected function maxActions(): int
    {
        return 12;
    }
}

