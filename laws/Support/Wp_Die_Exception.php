<?php
/**
 * wp_die() was called. WordPress would end the request here; the fake throws instead, so that
 * the plugin's own exit is never reached and the process lives on. Plugin_Fixture catches it.
 */

declare(strict_types=1);

namespace Laws\Support;

class Wp_Die_Exception extends \RuntimeException
{
    public function __construct(string $message, public readonly string $title = '', public readonly int $response = 500, public readonly mixed $original = null)
    {
        parent::__construct($message);
    }
}
