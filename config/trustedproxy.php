<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Set TRUSTED_PROXIES to a comma-separated list of proxy IPs or CIDRs
    | (for example "127.0.0.1" when Nginx sits on localhost behind Cloudflare
    | with set_real_ip_from). Leave empty in local development.
    |
    */

    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
