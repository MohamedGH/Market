<?php

return [
    'stripe' => [
        'secret' => env('STRIPE_SECRET_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'frontend_url' => env('STRIPE_FRONTEND_URL', 'http://localhost:5173'),
        'platform_fee_percent' => (float) env('STRIPE_PLATFORM_FEE_PERCENT', 0),
    ],
];
