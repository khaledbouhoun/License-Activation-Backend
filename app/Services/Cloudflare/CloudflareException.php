<?php

namespace App\Services\Cloudflare;

use RuntimeException;

/**
 * An error returned by (or while reaching) the Cloudflare API. The message
 * comes from Cloudflare's "errors" array and never contains the API token.
 */
class CloudflareException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 502, public readonly array $errors = [])
    {
        parent::__construct($message);
    }
}
