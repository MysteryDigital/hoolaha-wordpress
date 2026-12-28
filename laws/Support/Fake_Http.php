<?php
/**
 * The network behind wp_remote_request() and friends: WP_Http::request() in miniature.
 *
 * Follows core for what laws can observe: the http_request_args and pre_http_request filters,
 * reject_unsafe_urls (wp_http_validate_url), redirects, limit_response_size, streaming into a file,
 * timeouts. Hosts are routed to Http_Server objects; an unknown host is a recorded failure.
 * Not modelled: TLS (sslverify is only recorded), cookies, compression, proxies.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Fake_Http
{
    /** @var list<Http_Request> every request, in order */
    public array $log = [];

    /** @var array<string, Http_Server> host => server */
    private array $servers = [];

    /** @var array<string, string> host => IP address, for hosts that resolve */
    public array $dns = [];

    private const STATUS_TEXT = [200 => 'OK', 201 => 'Created', 204 => 'No Content', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect', 400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 409 => 'Conflict', 413 => 'Payload Too Large', 422 => 'Unprocessable Entity', 429 => 'Too Many Requests', 500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Unavailable'];

    public function __construct(private Fake_Wp $wp)
    {
    }

    /** @param string|list<string> $hosts */
    public function route(string|array $hosts, Http_Server $server): void
    {
        foreach ((array) $hosts as $host) {
            $this->servers[strtolower($host)] = $server;
        }
    }

    public function resolve(string $host, string $ip): void
    {
        $this->dns[strtolower($host)] = $ip;
    }

    public function lookup(string $host): string|false
    {
        return $this->gethostbyname($host);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    public function request(string $url, array $args = []): array|\WP_Error
    {
        $args += [
            'method' => 'GET', 'timeout' => 5, 'redirection' => 5, 'httpversion' => '1.0', 'user-agent' => 'WordPress/6.4.3; ' . $this->wp->blog->url,
            'reject_unsafe_urls' => false, 'blocking' => true, 'headers' => [], 'cookies' => [], 'body' => null, 'compress' => false, 'decompress' => true,
            'sslverify' => true, 'stream' => false, 'filename' => null, 'limit_response_size' => null,
        ];
        $args = $this->wp->hooks->apply('http_request_args', $args, [$url]);
        $pre = $this->wp->hooks->apply('pre_http_request', false, [$args, $url]);
        if ($pre !== false) {
            return $pre;
        }
        $args['method'] = strtoupper((string) $args['method']);
        if ($args['reject_unsafe_urls']) {
            $checked = $this->validate_url($url);
            if ($checked === false) {
                $this->record($args, $url, false, error: 'http_request_failed', outcome: 'blocked');
                return new \WP_Error('http_request_failed', 'A valid URL was not provided.');
            }
            $url = $checked;
        }
        $url = Kses::bad_protocol($url, ['http', 'https', 'ssl']);
        $parts = parse_url($url);
        if ($url === '' || $parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            $this->record($args, $url, false, error: 'http_request_failed', outcome: 'blocked');
            return new \WP_Error('http_request_failed', 'A valid URL was not provided.');
        }

        // WP_HTTP_BLOCK_EXTERNAL: core refuses every host that is not the site itself or in WP_ACCESSIBLE_HOSTS.
        if (($this->wp->constants['WP_HTTP_BLOCK_EXTERNAL'] ?? false) && ! in_array($parts['host'], array_filter([parse_url($this->wp->blog->url, PHP_URL_HOST), ...explode(',', ($this->wp->constants['WP_ACCESSIBLE_HOSTS'] ?? false) ? 'api.wordpress.org' : '')]), true)) {
            $this->record($args, $url, false, error: 'http_request_failed', outcome: 'blocked');
            return new \WP_Error('http_request_failed', 'User has blocked requests through HTTP.');
        }

        $redirects = 0;
        $redirected = false;
        while (true) {
            $entry = $this->record($args, $url, true, redirected: $redirected);
            $result = $this->send($entry, $args);
            if ($result instanceof \WP_Error) {
                $entry->error = (string) $result->get_error_code();
                return $this->wp->hooks->apply('http_response', $result, [$args, $url]);
            }
            $entry->status = $result['response']['code'];
            $location = $result['headers']['location'] ?? null;
            if (in_array($result['response']['code'], [301, 302, 303, 307, 308], true) && $location !== null && (int) $args['redirection'] > 0) {
                if (++$redirects > (int) $args['redirection']) {
                    return new \WP_Error('http_request_failed', 'Too many redirects.');
                }
                $url = $this->absolute($location, $url);
                if ($args['reject_unsafe_urls'] && $this->validate_url($url) === false) {
                    $this->record($args, $url, false, redirected: true, error: 'http_request_failed', outcome: 'blocked');
                    return new \WP_Error('http_request_failed', 'A valid URL was not provided.');
                }
                if (in_array($result['response']['code'], [301, 302, 303], true)) {
                    $args['method'] = 'GET';
                    $args['body'] = null;
                }
                $redirected = true;
                continue;
            }
            return $this->wp->hooks->apply('http_response', $result, [$args, $url]);
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    private function send(Http_Request $request, array $args): array|\WP_Error
    {
        $server = $this->servers[strtolower($request->host)] ?? null;
        if ($server === null) {
            $request->sent = false;
            $request->outcome = 'unresolved';
            return new \WP_Error('http_request_failed', "cURL error 6: Could not resolve host: {$request->host}");
        }
        $raw = $server->handle($request);
        if ($raw instanceof \WP_Error) {
            return $raw;
        }
        if (($raw['delay'] ?? 0) > (float) $args['timeout']) {
            return new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after ' . (int) ((float) $args['timeout'] * 1000) . ' milliseconds with 0 bytes received');
        }
        $body = (string) ($raw['body'] ?? '');
        if (! empty($args['limit_response_size'])) {
            $body = substr($body, 0, (int) $args['limit_response_size']);
        }
        $response = [
            'headers' => array_change_key_case($raw['headers'] ?? [], CASE_LOWER),
            'body' => $body,
            'response' => ['code' => $raw['status'], 'message' => self::STATUS_TEXT[$raw['status']] ?? ''],
            'cookies' => [],
            'filename' => null,
        ];
        if (! empty($args['stream']) && ! empty($args['filename'])) {
            file_put_contents((string) $args['filename'], $body);
            $response['body'] = '';
            $response['filename'] = $args['filename'];
        }
        return $response;
    }

    /** @param array<string, mixed> $args */
    private function record(array $args, string $url, bool $sent, bool $redirected = false, ?string $error = null, string $outcome = 'sent'): Http_Request
    {
        $p = parse_url($url) ?: [];
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $headers = [];
        foreach ((array) $args['headers'] as $k => $v) {
            $headers[(string) $k] = (string) $v;
        }
        $entry = new Http_Request(
            (string) $args['method'], $url, $scheme, strtolower((string) ($p['host'] ?? '')), (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80)),
            (string) ($p['path'] ?? '/'), (string) ($p['query'] ?? ''), $headers, is_string($args['body']) ? $args['body'] : (is_array($args['body']) ? http_build_query($args['body']) : ''),
            $args, $this->wp->now, $redirected, $sent, null, $error, $outcome
        );
        $this->log[] = $entry;
        return $entry;
    }

    private function absolute(string $location, string $base): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
            return $location;
        }
        $p = parse_url($base) ?: [];
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($p['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        return $origin . rtrim(dirname($p['path'] ?? '/'), '/') . '/' . $location;
    }

    /**
     * wp_http_validate_url(). Like core it does not block link-local addresses (169.254.x.x) or IPv6
     * literals, and it only looks at the first address of a name.
     */
    public function validate_url(string $url): string|false
    {
        $original = $url;
        $url = trim(str_replace(["\\", ' '], '', $url));
        $p = parse_url($url);
        if ($url === '' || $p === false || ! isset($p['scheme'], $p['host']) || ! in_array(strtolower($p['scheme']), ['http', 'https'], true)) {
            return false;
        }
        if (isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        if (preg_match('/[\s\x00-\x1f]/', $p['host']) || str_contains($p['host'], ':') && ! str_starts_with($p['host'], '[')) {
            return false;
        }
        $host = trim($p['host'], '.');
        $home = strtolower((string) parse_url($this->wp->home_url(), PHP_URL_HOST));
        if (strtolower($p['host']) !== $home) {
            $ip = $this->gethostbyname($host);
            if ($ip !== false) {
                $parts = array_map('intval', explode('.', $ip));
                $local = $parts[0] === 127 || $parts[0] === 10 || $parts[0] === 0 || ($parts[0] === 172 && $parts[1] >= 16 && $parts[1] <= 31) || ($parts[0] === 192 && $parts[1] === 168);
                if ($local && ! $this->wp->hooks->apply('http_request_host_is_external', false, [$host, $original])) {
                    return false;
                }
            }
        }
        if (empty($p['port'])) {
            return $url;
        }
        $allowed = [80, 443, 8080];
        $safe = (array) $this->wp->hooks->apply('http_allowed_safe_ports', $allowed, [$host, $original]);
        return in_array((int) $p['port'], $safe, true) || $p['port'] === parse_url($this->wp->home_url(), PHP_URL_PORT) ? $url : false;
    }

    /** gethostbyname() on the fake DNS, with the inet_aton spellings libc accepts (2130706433, 0x7f.1, 0177.0.0.1). */
    private function gethostbyname(string $host): string|false
    {
        $host = strtolower($host);
        if (preg_match('#^(([1-9]?\d|1\d\d|25[0-5]|2[0-4]\d)\.){3}([1-9]?\d|1\d\d|25[0-5]|2[0-4]\d)$#', $host)) {
            return $host;
        }
        if (isset($this->dns[$host])) {
            return $this->dns[$host];
        }
        if (preg_match('/^(0x[0-9a-f]+|0[0-7]*|[1-9][0-9]*)(\.(0x[0-9a-f]+|0[0-7]*|[1-9][0-9]*)){0,3}$/', $host)) {
            $nums = array_map(static fn (string $n): int => (int) intval($n, 0), explode('.', $host));
            $last = array_pop($nums);
            $addr = $last;
            foreach ($nums as $i => $n) {
                $addr += $n << (8 * (3 - $i));
            }
            return long2ip($addr & 0xFFFFFFFF) ?: false;
        }
        return false;
    }

    /** @return list<Http_Request> requests that were really sent, optionally to one host */
    public function sent(?string $host = null): array
    {
        return array_values(array_filter($this->log, static fn (Http_Request $r): bool => $r->sent && ($host === null || $r->host === strtolower($host))));
    }
}
