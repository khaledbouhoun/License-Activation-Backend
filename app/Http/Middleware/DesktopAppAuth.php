<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protects the admin (desktop) API with the shared X-Desktop-App-Key header.
 */
class DesktopAppAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('licensing.desktop_app_key', '');
        $given = (string) $request->header('X-Desktop-App-Key', '');

        // An unset key must never match an empty header, and the comparison
        // is constant-time so the key cannot be guessed byte by byte.
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        return $next($request);
    }
}
