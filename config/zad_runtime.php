<?php

// Values the code used to read with env() at runtime. Reading them here lets
// the start script cache the whole configuration (php artisan config:cache),
// so each request skips loading ~30 config files.
return [
    'rate_limits' => [
        'api' => (int) env('API_RATE_LIMIT_PER_MINUTE', 120),
        'cashier' => (int) env('CASHIER_RATE_LIMIT_PER_MINUTE', 600),
        'cashier_sale' => (int) env('CASHIER_SALE_RATE_LIMIT_PER_MINUTE', 240),
        'login' => (int) env('LOGIN_RATE_LIMIT_PER_MINUTE', 5),
        'social_auth' => (int) env('SOCIAL_AUTH_RATE_LIMIT_PER_MINUTE', 20),
        'social_auth_ip' => (int) env('SOCIAL_AUTH_IP_RATE_LIMIT_PER_MINUTE', 60),
        'order_rating' => (int) env('ORDER_RATING_RATE_LIMIT_PER_MINUTE', 6),
        'payment_action' => (int) env('PAYMENT_ACTION_RATE_LIMIT_PER_MINUTE', 30),
        'payment_status' => (int) env('PAYMENT_STATUS_RATE_LIMIT_PER_MINUTE', 120),
    ],
    'public_web_url' => env('ZAD_PUBLIC_WEB_URL', 'https://zad-sync-sa.onrender.com'),
    'app_url' => env('ZAD_APP_URL', 'https://zad-sync-sa.onrender.com'),
    'support_whatsapp' => env('ZAD_SUPPORT_WHATSAPP', ''),
    'zatca_env' => env('ZATCA_ENV', 'production'),
    'owner_email' => env('ZAD_OWNER_EMAIL', 'owner@zad.local'),
    // Requests slower than this are written to the log with their query count.
    'slow_request_ms' => (int) env('ZAD_SLOW_REQUEST_MS', 800),
];
