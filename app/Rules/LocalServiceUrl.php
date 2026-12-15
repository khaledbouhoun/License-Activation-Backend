<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A local origin for cloudflared, e.g. http://localhost:8080 or
 * https://192.168.1.10:8443. Scheme http/https, a host, an optional port,
 * no credentials, path, query or fragment.
 */
class LocalServiceUrl implements ValidationRule
{
    private const PATTERN = '~^https?://(localhost|(\d{1,3}\.){3}\d{1,3}|\[[0-9a-fA-F:]+\]|([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*)(:(?<port>\d{1,5}))?/?$~';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || strlen($value) > 255 || ! preg_match(self::PATTERN, $value, $m)) {
            $fail('The local service must look like http://localhost:8080.');

            return;
        }

        $port = $m['port'] ?? null;
        if ($port !== null && $port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            $fail('The port must be between 1 and 65535.');
        }
    }
}
