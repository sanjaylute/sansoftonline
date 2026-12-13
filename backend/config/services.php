<?php

return [
    'razorpay' => [
        'key' => env('RAZORPAY_KEY_ID'),
        'secret' => env('RAZORPAY_KEY_SECRET'),
    ],
    'paypal' => [
        'client_id' => env('PAYPAL_CLIENT_ID'),
        'secret' => env('PAYPAL_CLIENT_SECRET'),
        'base_url' => env('PAYPAL_BASE_URL', 'https://api-m.sandbox.paypal.com'),
    ],
    'payments' => [
        // The rate and markup are calculated only on the server. Configure the markup in Coolify.
        'usd_inr_markup_percent' => env('USD_INR_MARKUP_PERCENT', 3),
        'rate_cache_hours' => env('USD_INR_RATE_CACHE_HOURS', 6),
        'exchange_rate_url' => env('USD_INR_EXCHANGE_RATE_URL', 'https://open.er-api.com/v6/latest/USD'),
        'geoip_url' => env('PAYMENT_GEOIP_URL', 'https://ipapi.co/{ip}/country/'),
    ],
    'turnstile' => [
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],
    'social' => [
        'buffer_api_key' => env('BUFFER_API_KEY'),
        'site_url' => rtrim(env('SITE_URL', env('FRONTEND_URL', 'https://www.sansoftonline.com')), '/'),
    ],

];
