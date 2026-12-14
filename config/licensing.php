<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Desktop admin key
    |--------------------------------------------------------------------------
    |
    | Shared secret sent by the Softel Control desktop app in the
    | X-Desktop-App-Key header. Read through config() (never env() at
    | runtime) so it keeps working after `php artisan config:cache`.
    | An empty value disables every admin route.
    |
    */

    'desktop_app_key' => env('DESKTOP_APP_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Deactivation requires the licence key
    |--------------------------------------------------------------------------
    |
    | When true, DELETE /api/deactivate must include the licence key of the
    | subscription that owns the device. Set to false only as a temporary
    | transition for client builds that do not send it yet.
    |
    */

    'deactivate_requires_key' => (bool) env('LICENSE_DEACTIVATE_REQUIRES_KEY', true),

    /*
    |--------------------------------------------------------------------------
    | Response signing (ECDSA P-256, ES256)
    |--------------------------------------------------------------------------
    |
    | Base64 encoded PEM private key (EC prime256v1). Generate it with
    | `php artisan licensing:signing-key`. When empty, activation and check
    | responses are sent without a signature, exactly as before.
    |
    */

    'signing_key' => env('LICENSE_SIGNING_KEY', ''),

];
