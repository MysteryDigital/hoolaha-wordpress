<?php
/**
 * What happened in one simulated request: its output and how it ended.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Request_Result
{
    public function __construct(
        /** Everything echoed during the request. */
        public readonly string $output,
        /** Location of the redirect the plugin asked for, if the request ended in one. */
        public readonly ?string $redirect = null,
        public readonly ?int $redirect_status = null,
        /** Set when the request ended in wp_die(): a refused capability or nonce, usually. */
        public readonly ?Wp_Die_Exception $died = null,
    ) {
    }

    /** The request ended in a redirect, not in wp_die(). */
    public function completed(): bool
    {
        return $this->died === null && $this->redirect !== null;
    }

    public function refused(): bool
    {
        return $this->died !== null;
    }

    /** HTTP status of the answer: the wp_die response, the redirect status, or 200. */
    public function status(): int
    {
        return $this->died?->response ?? $this->redirect_status ?? 200;
    }
}
