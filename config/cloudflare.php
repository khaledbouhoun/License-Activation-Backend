<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cloudflare API (remotely managed tunnels)
    |--------------------------------------------------------------------------
    |
    | API token needs: Account > Cloudflare Tunnel > Edit, Zone > DNS > Edit,
    | Zone > Zone > Read. These values stay on the server only; the desktop
    | app never receives them.
    |
    */

    'api_token' => env('CLOUDFLARE_API_TOKEN', ''),

    'account_id' => env('CLOUDFLARE_ACCOUNT_ID', ''),

    'base_url' => env('CLOUDFLARE_API_BASE_URL', 'https://api.cloudflare.com/client/v4'),

    'timeout' => (int) env('CLOUDFLARE_API_TIMEOUT', 20),

    // Official Windows build of cloudflared offered to clients.
    'cloudflared_windows_url' => 'https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-windows-amd64.exe',

];
