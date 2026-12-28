<?php
/**
 * A pretend server behind Fake_Http.
 */

declare(strict_types=1);

namespace Laws\Support;

interface Http_Server
{
    /**
     * @return array{status: int, headers?: array<string, string>, body?: string, delay?: float}|\WP_Error
     *         delay is the seconds the server takes; longer than the request timeout means a timeout error
     */
    public function handle(Http_Request $request): array|\WP_Error;
}
