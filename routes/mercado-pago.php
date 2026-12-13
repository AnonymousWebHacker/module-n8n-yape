<?php

use Illuminate\Support\Facades\Route;
use Modules\PaymentGatewayManager\Http\MercadoPagoController;

Route::prefix('api/v1/payment-gateway-manager/mercado-pago')
    ->controller(MercadoPagoController::class)
    ->group(function (): void {
        Route::middleware(['api', 'auth:sanctum', 'throttle:20,1'])->group(function (): void {
            Route::get('settings', 'settings');
            Route::post('connect', 'connect');
            Route::delete('connection', 'disconnect');
            Route::post('invoices/{invoice}/checkout', 'checkout')->whereNumber('invoice');
        });
        Route::get('assets/logo-v1.png', 'logo')->name('pgm.mercado-pago.logo');
        Route::post('notifications', 'webhook')->middleware('throttle:120,1')->name('pgm.mercado-pago.webhook');
    });

Route::get('payment-gateways/mercado-pago/callback', [MercadoPagoController::class, 'callback'])
    ->middleware(['web', 'auth:sanctum', 'throttle:20,1'])->name('pgm.mercado-pago.callback');
