<?php

return [
    'client_id' => env('MERCADO_PAGO_CLIENT_ID'),
    'client_secret' => env('MERCADO_PAGO_CLIENT_SECRET'),
    'redirect_uri' => env('MERCADO_PAGO_REDIRECT_URI'),
    'webhook_secret' => env('MERCADO_PAGO_WEBHOOK_SECRET'),
    'sandbox_orders_oauth' => env('MERCADO_PAGO_SANDBOX_ORDERS_OAUTH', false),
    'sandbox_seller_id' => env('MERCADO_PAGO_SANDBOX_SELLER_ID'),
    'live' => env('MERCADO_PAGO_LIVE', false),
    'pkce' => env('MERCADO_PAGO_PKCE', false),
];
