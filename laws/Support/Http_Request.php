<?php
/**
 * One request the plugin (through WordPress) tried to send. Recorded for every host, including
 * the ones that never left the machine (blocked by reject_unsafe_urls, no such host).
 */

declare(strict_types=1);

namespace Laws\Support;

final class Http_Request
{
    /**
     * @param array<string, string> $headers  as the plugin sent them, names as given
     * @param array<string, mixed>  $args     the WP_Http arguments after the http_request_args filter
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly string $path,
        public readonly string $query,
        public readonly array $headers,
        public readonly string $body,
        public readonly array $args,
        public readonly int $at,
        public readonly bool $redirected = false,
        /** False when WordPress refused the URL before sending. */
        public bool $sent = true,
        public ?int $status = null,
        /** Error code of a WP_Error answer. */
        public ?string $error = null,
        /** sent: reached a server. blocked: WordPress refused the URL (reject_unsafe_urls). unresolved: no server answers for that host. */
        public string $outcome = 'sent',
    ) {
    }

    /** Header lookup, case-insensitive. */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null the JSON body, if it is JSON */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** Everything that identifies the request in one string, for scanning for leaked data. */
    public function dump(): string
    {
        return $this->method . ' ' . $this->url . "\n" . json_encode($this->headers) . "\n" . $this->body;
    }
}
