<?php
/**
 * Every host that is not Hoolaha: cover image hosts, storage, anything a URL in article data can point to.
 * Responses are configured per host and path; an unconfigured path on a known host answers 404.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Fake_Web implements Http_Server
{
    /** @var array<string, array<string, array{status: int, headers: array<string, string>, body: string, delay: float}>> host => path => response */
    private array $routes = [];

    /** @var list<string> hosts that exist (even with no route) */
    private array $hosts = [];

    public function __construct(private Fake_Http $http)
    {
    }

    /**
     * Make a host exist and answer one path.
     *
     * @param array<string, string> $headers
     */
    public function respond(string $url, int $status = 200, string $body = '', array $headers = [], float $delay = 0.0): void
    {
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        $this->exist($host);
        $this->routes[$host][($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '')] = ['status' => $status, 'headers' => $headers, 'body' => $body, 'delay' => $delay];
    }

    /** Serve a real image (header bytes are valid, the rest is padding). Returns the URL. */
    public function image(string $url, string $type = 'png', int $bytes = 2048, ?string $content_type = null, float $delay = 0.0): string
    {
        $this->respond($url, 200, self::image_bytes($type, $bytes), ['Content-Type' => $content_type ?? "image/{$type}"], $delay);
        return $url;
    }

    public function redirect(string $from, string $to, int $status = 302): void
    {
        $this->respond($from, $status, '', ['Location' => $to]);
    }

    /** Make a name resolve to an address (for the unsafe-URL checks) and exist as a host. */
    public function host_at(string $host, string $ip): void
    {
        $this->http->resolve($host, $ip);
        $this->exist($host);
    }

    public function exist(string $host): void
    {
        $host = strtolower($host);
        if (! in_array($host, $this->hosts, true)) {
            $this->hosts[] = $host;
            $this->http->route($host, $this);
        }
    }

    public function handle(Http_Request $request): array
    {
        $key = $request->path . ($request->query !== '' ? '?' . $request->query : '');
        $route = $this->routes[$request->host][$key] ?? $this->routes[$request->host][$request->path] ?? null;
        return $route ?? ['status' => 404, 'headers' => ['Content-Type' => 'text/plain'], 'body' => 'not found'];
    }

    /** Bytes that getimagesize() accepts as the given type, padded to the size. */
    public static function image_bytes(string $type, int $bytes): string
    {
        $head = match ($type) {
            'png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
            'gif' => base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'),
            'jpg', 'jpeg' => base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='),
            'webp' => base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA=='),
            default => 'not an image',
        };
        return strlen($head) >= $bytes ? $head : $head . str_repeat("\0", $bytes - strlen($head));
    }
}
