<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Legacy clients (transition switch)
    |--------------------------------------------------------------------------
    |
    | Before per-employee tokens, every client (old mobile APKs, the Windows
    | back-office) was authorized by the shared X-API-KEY alone. While this is
    | true, requests WITHOUT a bearer token are still accepted with the old
    | permissions so those clients keep working during the rollout, except
    | that they can no longer overwrite lines written by an up-to-date client
    | or corrected by an administrator.
    |
    | This is NOT secure (the shared key is extractable from the APK). Turn it
    | off as soon as every phone and the Windows app are updated. Default: off.
    |
    */
    'legacy_clients' => (bool) env('ALLOW_LEGACY_CLIENTS', false),

    /*
    |--------------------------------------------------------------------------
    | Rate limits (requests per minute)
    |--------------------------------------------------------------------------
    |
    | Authenticated traffic is limited per employee, so phones sharing a site's
    | Wi-Fi (one public IP) no longer share one budget. Requests without a
    | token (login screen, legacy clients) are limited per device id when the
    | client sends X-Device-Id, otherwise per IP.
    |
    */
    'rate_limits' => [
        'per_user' => (int) env('RATE_LIMIT_PER_USER', 300),
        'per_device' => (int) env('RATE_LIMIT_PER_DEVICE', 300),
        'per_ip' => (int) env('RATE_LIMIT_PER_IP', 600),
        'login_per_user' => (int) env('RATE_LIMIT_LOGIN_PER_USER', 10),
        'login_per_ip' => (int) env('RATE_LIMIT_LOGIN_PER_IP', 60),
    ],

    /*
    | Database lock contention: attempts of the inventory write transaction
    | (deadlock 1213 / lock wait timeout) before answering 503 + Retry-After.
    */
    'write_attempts' => (int) env('INVENTORY_WRITE_ATTEMPTS', 3),
    'busy_retry_after' => (int) env('INVENTORY_BUSY_RETRY_AFTER', 2),
];
