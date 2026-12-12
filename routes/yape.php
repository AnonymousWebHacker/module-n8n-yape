<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\PaymentGatewayManager\Http\CompanyWalletNotificationController;
use Modules\PaymentGatewayManager\Http\YapeDemoPaymentController;
use Modules\PaymentGatewayManager\Http\YapePaymentNoticeController;
use Modules\PaymentGatewayManager\Http\YapePilotSettingsController;
use Modules\PaymentGatewayManager\Http\YapeTestNoticeController;

Route::get('/admin/settings/payment-gateway-manager', function (Request $request) {
    // The SPA restores the active company after loading. A browser navigation
    // has no company header, so require an owned membership before serving it.
    $user = $request->user();
    abort_unless($user && $user->companies()->where('owner_id', $user->id)->exists(), 403);

    return response()->view('app')->header('Cache-Control', 'no-store');
})->middleware(['web', 'install', 'redirect-if-unauthenticated'])->name('pgm.company.settings');

Route::prefix('api/v1/payment-gateway-manager/notifications')
    ->middleware(['api', 'auth:sanctum'])
    ->controller(CompanyWalletNotificationController::class)
    ->group(function (): void {
        Route::get('settings', 'show');
        Route::put('settings', 'update')->middleware('throttle:10,1');
        Route::get('review', 'review');
    });

Route::post('api/v1/payment-gateway-manager/notifications/{receiverKey}', [CompanyWalletNotificationController::class, 'receive'])
    ->where('receiverKey', '[A-Za-z0-9]{48}')
    ->middleware(['api', 'throttle:120,1'])
    ->name('pgm.wallet.notifications');

Route::post('api/v1/payment-gateway-manager/yape/test-notices', YapeTestNoticeController::class)
    ->middleware('throttle:60,1')
    ->name('pgm.yape.test-notices');

Route::post('api/v1/payment-gateway-manager/yape/notifications', YapePaymentNoticeController::class)
    ->middleware('throttle:120,1')
    ->name('pgm.yape.notifications');

Route::prefix('api/v1/super-admin/payment-gateway-manager')
    ->middleware(['api', 'auth:sanctum', 'super-admin', 'not-managed'])
    ->controller(YapePilotSettingsController::class)
    ->group(function (): void {
        Route::get('settings', 'show');
        Route::put('settings', 'update');
    });

Route::get('yape/assets/logo-v1.png', [YapeDemoPaymentController::class, 'logo'])->name('pgm.yape.logo');

Route::prefix('yape/{token}')
    ->where(['token' => '[A-Za-z0-9]{48}'])
    ->middleware('web')
    ->controller(YapeDemoPaymentController::class)
    ->group(function (): void {
        Route::get('/', 'show')->middleware('throttle:30,1')->name('pgm.yape.checkout.show');
        Route::get('/status', 'status')->middleware('throttle:60,1')->name('pgm.yape.checkout.status');
        Route::get('/recibo', 'receipt')->middleware(['signed', 'throttle:15,1'])->name('pgm.yape.checkout.receipt');
        Route::post('/', 'confirm')->middleware('throttle:12,1')->name('pgm.yape.checkout.confirm');
    });

// Keep links already sent to customers working during rollout.
Route::prefix('yape/demo/{token}')
    ->where(['token' => '[A-Za-z0-9]{48}'])
    ->middleware('web')
    ->controller(YapeDemoPaymentController::class)
    ->group(function (): void {
        Route::get('/', 'show')->middleware('throttle:30,1')->name('pgm.yape.demo.show');
        Route::get('/status', 'status')->middleware('throttle:60,1')->name('pgm.yape.demo.status');
        Route::get('/recibo', 'receipt')->middleware(['signed', 'throttle:15,1'])->name('pgm.yape.demo.receipt');
        Route::post('/', 'confirm')->middleware('throttle:12,1')->name('pgm.yape.demo.confirm');
    });
