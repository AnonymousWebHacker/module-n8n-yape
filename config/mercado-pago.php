<?php

return [
    'client_id' => env('MERCADO_PAGO_CLIENT_ID'),
    'client_secret' => env('MERCADO_PAGO_CLIENT_SECRET'),
    'redirect_uri' => env('MERCADO_PAGO_REDIRECT_URI'),
    'webhook_secret' => env('MERCADO_PAGO_WEBHOOK_SECRET'),
    'sandbox_orders_accounting_company_id' => env('MERCADO_PAGO_SANDBOX_ORDERS_ACCOUNTING_COMPANY_ID'),
    'sandbox_preferences' => env('MERCADO_PAGO_SANDBOX_PREFERENCES', false),
    'sandbox_direct_orders' => env('MERCADO_PAGO_SANDBOX_DIRECT_ORDERS', false),
    'sandbox_orders_app_id' => env('MERCADO_PAGO_SANDBOX_ORDERS_APP_ID'),
    'sandbox_access_token' => env('MERCADO_PAGO_SANDBOX_ACCESS_TOKEN'),
    'sandbox_control_order_id' => env('MERCADO_PAGO_SANDBOX_CONTROL_ORDER_ID'),
    'sandbox_orders_oauth' => env('MERCADO_PAGO_SANDBOX_ORDERS_OAUTH', false),
    'sandbox_seller_id' => env('MERCADO_PAGO_SANDBOX_SELLER_ID'),
    'poll_orders' => env('MERCADO_PAGO_POLL_ORDERS', false),
    'live' => env('MERCADO_PAGO_LIVE', false),
    'pkce' => env('MERCADO_PAGO_PKCE', false),
];
