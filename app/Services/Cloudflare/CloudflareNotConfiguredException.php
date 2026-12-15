<?php

namespace App\Services\Cloudflare;

use RuntimeException;

class CloudflareNotConfiguredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Cloudflare is not configured on the server.');
    }
}
