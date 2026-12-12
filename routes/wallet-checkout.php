<?php

use Illuminate\Support\Facades\Route;
use Modules\PaymentGatewayManager\Http\CompanyYapeCheckoutController;

Route::post('api/v1/payment-gateway-manager/yape/invoices/{invoice}/checkout', [CompanyYapeCheckoutController::class, 'create'])
    ->whereNumber('invoice')->middleware(['api', 'auth:sanctum', 'company', 'throttle:20,1'])
    ->name('pgm.yape.checkout.create');
