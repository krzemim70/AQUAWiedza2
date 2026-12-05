<?php

return [
    'driver' => env('PAYMENTS_DRIVER', 'fake'),
    'allow_fake' => (bool) env('PAYMENTS_ALLOW_FAKE', false),
    'sandbox' => (bool) env('PAYMENTS_SANDBOX', true),

    'fake' => [
        'webhook_secret' => env('PAYMENTS_FAKE_WEBHOOK_SECRET', 'aikwarium-fake-webhook-secret'),
        'auto_succeed_refunds' => (bool) env('PAYMENTS_FAKE_AUTO_SUCCEED_REFUNDS', true),
        'fail_payments' => false,
        'fail_refunds' => false,
        'redirect_base_url' => env('PAYMENTS_FAKE_REDIRECT_BASE_URL', '/_symulator-platnosci'),
    ],
];
