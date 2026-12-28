<?php
/**
 * A stateful in-memory Hoolaha server for exactly the routes of doc/design/hoolaha-api-contract.md.
 *
 * Keys, brands, articles, a monthly article quota, connected channels, an idempotency store and
 * per-platform publish outcomes. Switches inject outages, rate limits, server errors, malformed or
 * oversized bodies and hostile strings. Every request is recorded in $requests.
 *
 * Fidelity limits: the route table and the error shapes follow the contract, not the Go source.
 * "queued" posts never occur, publishing is synchronous. Rate limiting is only what a switch says.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Fake_Hoolaha implements Http_Server
{
    public const HOSTS = ['hoolaha.net', 'staging.hoolaha.example'];

    /** The value of the HOOLAHA_API_KEY constant (see shims/constants.php); issued by the fixture. */
    public const CONSTANT_KEY = 'hk_const_0001';

    public const HOSTILE = [
        '<script>alert(1)</script>', '"><img src=x onerror=alert(1)>', "' OR 1=1 --", '{{7*7}}', '<?php echo 1; ?>', 'javascript:alert(1)',
        "\u{202E}evil", '%s%s%n', '<iframe src="https://evil.example/x"></iframe>', "line1\nline2", '&lt;b&gt;bold&lt;/b&gt;', 'a"b\'c<d>&e',
        '<a href="javascript:alert(1)" onclick="x()">link</a>', "</p><!-- wp:html --><script>1</script><!-- /wp:html -->", '[shortcode attr="1"]',
    ];

    /** @var list<Http_Request> every request that reached the host, in order */
    public array $requests = [];

    /** @var array<string, array{tenant: string, scopes: list<string>, revoked: bool}> */
    public array $keys = [];

    /** @var array<string, array{tenant: string, name: string, articles: array<string, array<string, mixed>>, channels: list<array{platform: string, handle: string}>}> */
    public array $brands = [];

    /** @var array{used: int, cap: int} */
    public array $quota = ['used' => 0, 'cap' => 4];

    /** @var array<string, array{brand: string, hash: string, post: string}> idempotency key => what it created */
    public array $idempotency = [];

    /** @var array<string, array<string, mixed>> */
    public array $posts = [];

    /** Switches. */
    public bool $outage = false;
    public ?int $force_status = null;
    public int $rate_limit_next = 0;
    public bool $publish_quota_exceeded = false;
    public float $delay = 0.0;
    public bool $malformed_json = false;
    public bool $wrong_shape = false;
    public bool $hostile = false;
    public int $oversize = 0;
    public bool $suspended = false;
    public string $plan = 'paid';
    public int $daily_publish_cap = 20;

    /** @var array<string, array<string, mixed>> platform => outcome spec for every publish */
    public array $outcomes = [];

    /** @var array<string, list<array<string, mixed>>> platform => one-shot outcomes, used first */
    public array $outcome_queue = [];

    /** @var list<array{status: int, code: string, error: string, match: string}> one-shot error answers, used first */
    private array $scripted = [];

    private int $counter = 0;

    /** @var array<string, string> brand|slug => where the unauthenticated cover route redirects */
    private array $cover_targets = [];

    public function __construct(private Fake_Wp $wp)
    {
    }

    // Setup

    /**
     * @param list<string>|null $scopes
     */
    public function issue_key(?array $scopes = null, string $tenant = 't1', ?string $value = null): string
    {
        $key = $value ?? sprintf('hk_live_%06d', ++$this->counter);
        $this->keys[$key] = ['tenant' => $tenant, 'scopes' => $scopes ?? ['articlefactory', 'publish'], 'revoked' => false];
        return $key;
    }

    public function revoke_key(string $key): void
    {
        $this->keys[$key]['revoked'] = true;
    }

    public function restore_key(string $key): void
    {
        $this->keys[$key]['revoked'] = false;
    }

    /** @param list<string> $scopes */
    public function set_scopes(string $key, array $scopes): void
    {
        $this->keys[$key]['scopes'] = $scopes;
    }

    public function add_brand(string $tenant = 't1', string $name = 'Brand'): string
    {
        $id = sprintf('%08x-1111-4111-8111-%012x', 0xB0000000 + ++$this->counter, $this->counter);
        $this->brands[$id] = ['tenant' => $tenant, 'name' => $name, 'articles' => [], 'channels' => []];
        return $id;
    }

    public function add_article(string $brand, string $slug, string $title = 'An article', string $markdown = "## Heading\n\nBody text.\n", string $excerpt = 'An excerpt.', ?string $cover = null, ?int $published_at = null): void
    {
        $this->brands[$brand]['articles'][$slug] = ['title' => $title, 'excerpt' => $excerpt, 'markdown' => $markdown, 'cover' => $cover, 'published_at' => $published_at ?? $this->wp->now, 'live' => true];
    }

    /** The upstream edit or regenerate: new text and a newer publishedAt (the only change signal there is). */
    public function republish(string $brand, string $slug, ?string $markdown = null, ?string $title = null): void
    {
        $a = &$this->brands[$brand]['articles'][$slug];
        $a['markdown'] = $markdown ?? $a['markdown'] . "\n\nUpdated.\n";
        $a['title'] = $title ?? $a['title'];
        $a['published_at'] = max($this->wp->now, $a['published_at'] + 1);
    }

    public function remove_article(string $brand, string $slug): void
    {
        $this->brands[$brand]['articles'][$slug]['live'] = false;
    }

    public function connect_channel(string $brand, string $platform, string $handle = '@handle'): void
    {
        $this->brands[$brand]['channels'][] = ['platform' => $platform, 'handle' => $handle];
    }

    public function disconnect_channel(string $brand, string $platform): void
    {
        $this->brands[$brand]['channels'] = array_values(array_filter($this->brands[$brand]['channels'], static fn (array $c): bool => $c['platform'] !== $platform));
    }

    /** The API URL of a generated cover and where it redirects to. */
    public function generated_cover(string $brand, string $slug, string $target): string
    {
        $this->cover_targets["{$brand}|{$slug}"] = $target;
        return "https://hoolaha.net/api/public/articlefactory/brands/{$brand}/articles/{$slug}/cover";
    }

    /** Make the next $count matching requests fail with this status. $match is a substring of the path, '' for any. */
    public function fail_next(int $status, string $code = '', int $count = 1, string $match = ''): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->scripted[] = ['status' => $status, 'code' => $code, 'error' => $status === 429 && $code === '' ? 'rate limit exceeded' : 'error', 'match' => $match];
        }
    }

    public function clear_scripted(): void
    {
        $this->scripted = [];
    }

    /** @param array<string, mixed> $outcome e.g. ['status' => 'failed', 'errorCode' => 'rate_limited', 'retryable' => true] */
    public function queue_outcome(string $platform, array $outcome): void
    {
        $this->outcome_queue[$platform][] = $outcome;
    }

    /** @return list<array<string, mixed>> posts the server created (not replays), oldest first */
    public function created_posts(): array
    {
        return array_values($this->posts);
    }

    /** @return list<Http_Request> */
    public function requests_to(string $method, string $path_contains): array
    {
        return array_values(array_filter($this->requests, static fn (Http_Request $r): bool => $r->method === $method && str_contains($r->path, $path_contains)));
    }

    public function hostile(int $seed): string
    {
        return self::HOSTILE[abs($seed) % count(self::HOSTILE)];
    }

    // Server

    public function handle(Http_Request $r): array|\WP_Error
    {
        $this->requests[] = $r;
        if ($this->outage) {
            return new \WP_Error('http_request_failed', 'cURL error 7: Failed to connect to hoolaha.net port 443 after 3 ms: Connection refused');
        }
        if ($r->scheme !== 'https') {
            return ['status' => 301, 'headers' => ['Location' => 'https://' . $r->host . $r->path]];
        }
        $answer = $this->dispatch($r);
        $answer['delay'] = $this->delay;
        if ($this->oversize > 0 && isset($answer['body']) && strlen($answer['body']) < $this->oversize) {
            $answer['body'] = str_pad($answer['body'], $this->oversize, ' ');
        }
        return $answer;
    }

    /** @return array{status: int, headers?: array<string, string>, body?: string} */
    private function dispatch(Http_Request $r): array
    {
        foreach ($this->scripted as $i => $s) {
            if ($s['match'] === '' || str_contains($r->path, $s['match'])) {
                unset($this->scripted[$i]);
                $this->scripted = array_values($this->scripted);
                return $this->error($s['status'], $s['error'], $s['code']);
            }
        }
        if ($this->rate_limit_next > 0) {
            $this->rate_limit_next--;
            return $this->error(429, 'rate limit exceeded');
        }
        if ($this->force_status !== null) {
            return $this->error($this->force_status, 'forced', $this->force_status === 503 ? 'publishing_disabled' : '');
        }
        $path = $r->path;
        if (! str_starts_with($path, '/api/')) {
            return $this->error(404, 'not found');
        }
        $path = substr($path, 4);

        if (preg_match('#^/public/articlefactory/brands/([^/]+)/articles/([^/]+)/cover$#', $path, $m) && $r->method === 'GET') {
            $target = $this->cover_targets[rawurldecode($m[1]) . '|' . rawurldecode($m[2])] ?? null;
            return $target === null ? $this->error(404, 'not found') : ['status' => 302, 'headers' => ['Location' => $target, 'Cache-Control' => 'public, max-age=60']];
        }

        $key = $this->authenticate($r);
        if ($key === null) {
            return $this->error(401, 'unauthorized');
        }
        $tenant = $this->keys[$key]['tenant'];
        $scopes = $this->keys[$key]['scopes'];
        $need = str_contains($path, 'publish') ? 'publish' : 'articlefactory';
        if (! in_array($need, $scopes, true)) {
            return $this->error(401, 'unauthorized'); // Same answer as a bad key: Hoolaha has no scope oracle.
        }
        if ($this->suspended) {
            return $this->error(403, 'account suspended', 'tenant_suspended');
        }
        if ($this->malformed_json) {
            return ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"articles": [ {"slug": '];
        }
        if ($this->wrong_shape) {
            return $this->json(200, ['unexpected' => true]);
        }

        if ($r->method === 'GET' && preg_match('#^/public/articlefactory/brands/([^/]+)/index\.json$#', $path, $m)) {
            return $this->article_index($tenant, rawurldecode($m[1]));
        }
        if ($r->method === 'GET' && preg_match('#^/public/articlefactory/brands/([^/]+)/articles/([^/]+)\.md$#', $path, $m)) {
            return $this->article($tenant, rawurldecode($m[1]), rawurldecode($m[2]));
        }
        if ($r->method === 'GET' && $path === '/api/articlefactory/quota') {
            return $this->json(200, ['used' => $this->quota['used'], 'cap' => $this->quota['cap'], 'periodStart' => $this->rfc(strtotime(gmdate('Y-m-01', $this->wp->now) . ' UTC')), 'periodEnd' => $this->rfc(strtotime(gmdate('Y-m-01', $this->wp->now) . ' +1 month UTC'))]);
        }
        if ($r->method === 'GET' && $path === '/api/publish/v1/channels') {
            return $this->channels($tenant);
        }
        if ($r->method === 'POST' && $path === '/api/publish/v1/posts') {
            return $this->create_post($r, $tenant);
        }
        if ($r->method === 'GET' && preg_match('#^/api/publish/v1/posts/([^/]+)$#', $path, $m)) {
            $id = rawurldecode($m[1]);
            return isset($this->posts[$id]) ? $this->json(200, $this->post_body($id)) : $this->error(404, 'post not found', 'post_not_found');
        }
        return $this->error(404, 'not found');
    }

    private function authenticate(Http_Request $r): ?string
    {
        $h = $r->header('Authorization');
        if ($h === null || ! preg_match('/^Bearer (\S+)$/', $h, $m)) {
            return null;
        }
        $k = $this->keys[$m[1]] ?? null;
        return $k !== null && ! $k['revoked'] ? $m[1] : null;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function json(int $status, mixed $data, array $headers = []): array
    {
        return ['status' => $status, 'headers' => ['Content-Type' => 'application/json'] + $headers, 'body' => (string) json_encode($data)];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function error(int $status, string $message, string $code = ''): array
    {
        return $this->json($status, ['error' => $message] + ($code !== '' ? ['code' => $code] : []));
    }

    private function rfc(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function article_index(string $tenant, string $brand): array
    {
        $list = [];
        if (($this->brands[$brand]['tenant'] ?? null) === $tenant) {
            $articles = array_filter($this->brands[$brand]['articles'], static fn (array $a): bool => $a['live']);
            uasort($articles, static fn (array $a, array $b): int => $b['published_at'] <=> $a['published_at']);
            foreach (array_slice($articles, 0, 100, true) as $slug => $a) {
                $list[] = ['slug' => (string) $slug, 'title' => $this->text($a['title'], $slug, 'title'), 'excerpt' => $this->text($a['excerpt'], $slug, 'excerpt'), 'coverImageUrl' => $a['cover'], 'publishedAt' => $this->rfc($a['published_at'])];
            }
        }
        // An unknown brand and a foreign brand look the same as an empty one.
        return $this->json(200, ['articles' => $list]);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function article(string $tenant, string $brand, string $slug): array
    {
        $a = ($this->brands[$brand]['tenant'] ?? null) === $tenant ? ($this->brands[$brand]['articles'][$slug] ?? null) : null;
        if ($a === null || ! $a['live']) {
            return $this->error(404, 'article not found');
        }
        return $this->json(200, ['title' => $this->text($a['title'], $slug, 'title'), 'excerpt' => $this->text($a['excerpt'], $slug, 'excerpt'), 'coverImageUrl' => $a['cover'], 'publishedAt' => $this->rfc($a['published_at']), 'markdown' => $this->hostile ? $a['markdown'] . "\n\n" . $this->hostile(crc32($slug)) . "\n" : $a['markdown']]);
    }

    private function text(string $value, string $slug, string $field): string
    {
        return $this->hostile ? $this->hostile(crc32($slug . $field)) : $value;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function channels(string $tenant): array
    {
        $out = [];
        foreach ($this->brands as $id => $b) {
            if ($b['tenant'] !== $tenant) {
                continue;
            }
            foreach ($b['channels'] as $c) {
                $out[] = ['brandId' => $id, 'platform' => $c['platform'], 'displayHandle' => $this->hostile ? $this->hostile(crc32($id . $c['platform'])) : $c['handle']];
            }
        }
        return $this->json(200, ['channels' => $out]);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function create_post(Http_Request $r, string $tenant): array
    {
        if (strlen($r->body) > 66 * 1024) {
            return $this->error(413, 'request body too large');
        }
        $idem = $r->header('Idempotency-Key');
        if ($idem === null || ! preg_match('/^[\x20-\x7e]{1,128}$/', $idem)) {
            return $this->error(400, 'invalid Idempotency-Key', 'invalid_request');
        }
        $body = $r->json();
        if ($body === null || ! is_string($body['brandId'] ?? null) || ! is_string($body['text'] ?? null) || ! is_array($body['platforms'] ?? null) || (isset($body['language']) && ! is_string($body['language']))) {
            return $this->error(400, 'invalid request body', 'invalid_request');
        }
        $platforms = array_values(array_unique(array_map('strval', $body['platforms'])));
        if (trim($body['text']) === '' || mb_strlen($body['text']) > 50000 || count($platforms) < 1 || count($platforms) > 10) {
            return $this->error(400, 'invalid request body', 'invalid_request');
        }
        $sorted = $platforms;
        sort($sorted);
        $hash = sha1((string) json_encode([$body['brandId'], $body['text'], $body['language'] ?? null, $sorted]));
        if (isset($this->idempotency[$idem])) {
            if ($this->idempotency[$idem]['hash'] !== $hash) {
                return $this->error(409, 'idempotency key reuse', 'idempotency_key_reuse');
            }
            return $this->json(200, $this->post_body($this->idempotency[$idem]['post']), ['Idempotent-Replay' => 'true']);
        }
        $brand = $this->brands[$body['brandId']] ?? null;
        $connected = $brand !== null && $brand['tenant'] === $tenant ? array_column($brand['channels'], 'platform') : [];
        $missing = array_values(array_diff($platforms, $connected));
        if ($missing !== []) {
            return $this->json(422, ['error' => 'channel not connected', 'code' => 'channel_not_connected', 'details' => ['platforms' => $missing]]);
        }
        $today = gmdate('Y-m-d', $this->wp->now);
        $made_today = count(array_filter($this->posts, static fn (array $p): bool => $p['day'] === $today && $p['tenant'] === $tenant));
        if ($this->publish_quota_exceeded || $made_today >= $this->daily_publish_cap) {
            return $this->error(429, 'daily publish limit reached', 'publish_quota_exceeded');
        }

        $id = 'hp_' . sprintf('%05d', ++$this->counter);
        $channels = [];
        foreach ($platforms as $platform) {
            $channels[] = $this->outcome($platform, $id);
        }
        $this->posts[$id] = ['id' => $id, 'tenant' => $tenant, 'brand' => $body['brandId'], 'text' => $body['text'], 'platforms' => $platforms, 'language' => $body['language'] ?? null, 'key' => $idem, 'at' => $this->wp->now, 'day' => $today, 'channels' => $channels];
        $this->idempotency[$idem] = ['brand' => $body['brandId'], 'hash' => $hash, 'post' => $id];
        return $this->json(201, $this->post_body($id));
    }

    /** @return array<string, mixed> */
    private function outcome(string $platform, string $post_id): array
    {
        if ($this->plan === 'free' && $platform === 'x') {
            return ['platform' => $platform, 'status' => 'skipped', 'reason' => 'plan_restricted'];
        }
        $spec = ! empty($this->outcome_queue[$platform]) ? array_shift($this->outcome_queue[$platform]) : ($this->outcomes[$platform] ?? ['status' => 'posted']);
        $channel = ['platform' => $platform] + $spec;
        if ($channel['status'] === 'posted') {
            $channel += ['platformPostId' => "{$platform}_{$post_id}", 'publishedAt' => $this->rfc($this->wp->now)];
        }
        if ($this->hostile && isset($channel['errorMessage'])) {
            $channel['errorMessage'] = $this->hostile(crc32($post_id . $platform));
        }
        return $channel;
    }

    /** @return array<string, mixed> */
    private function post_body(string $id): array
    {
        $post = $this->posts[$id];
        $states = array_column($post['channels'], 'status');
        $status = match (true) {
            $states === [] => 'queued',
            ! in_array('posted', $states, true) => 'failed',
            in_array('failed', $states, true) => 'partial',
            default => 'posted',
        };
        return ['postId' => $id, 'status' => $status, 'channels' => $post['channels']];
    }
}
