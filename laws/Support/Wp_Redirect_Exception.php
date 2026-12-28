<?php
/**
 * wp_redirect() or wp_safe_redirect() was called. The redirect is recorded and thrown, so that the
 * plugin's exit after it is never reached. Plugin_Fixture catches it and reports the location.
 */

declare(strict_types=1);

namespace Laws\Support;

class Wp_Redirect_Exception extends \RuntimeException
{
    public function __construct(public readonly string $location, public readonly int $status = 302)
    {
        parent::__construct("redirect to {$location}");
    }
}
