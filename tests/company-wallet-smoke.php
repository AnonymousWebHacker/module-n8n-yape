<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

$host = $argv[1] ?? throw new RuntimeException('Pass the InvoiceShelf root as the first argument.');
putenv('APP_ENV=testing');
putenv('APP_KEY=base64:'.base64_encode(random_bytes(32)));
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=:memory:');
putenv('CACHE_STORE=array');
putenv('SESSION_DRIVER=array');
require $host.'/vendor/autoload.php';
require_once __DIR__.'/../app/Http/CompanyWalletNotificationController.php';
require_once __DIR__.'/../app/Support/YapeReconciliationService.php';
$app = require $host.'/bootstrap/app.php';
$app->instance('request', Request::create('http://localhost'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('An in-memory testing database is mandatory.');
}
if (! $app['router']->has('pgm.wallet.notifications')) {
    require __DIR__.'/../routes/yape.php';
}
foreach ([
    '2026_12_02_000002_create_yape_pilot_settings.php',
    '2026_12_02_000004_create_yape_demo_payments.php',
    '2026_12_07_000006_add_reconciliation_status_to_yape_checkouts.php',
    '2026_12_12_000010_create_company_wallet_receivers.php',
] as $migration) {
    (require __DIR__.'/../database/migrations/'.$migration)->up();
}
Schema::create('invoices', function (Blueprint $table): void {
    $table->id();
    $table->unsignedInteger('company_id');
});

$first = Str::random(48);
$second = Str::random(48);
$token = Str::random(64);
foreach ([$first, $second] as $i => $key) {
    DB::table('pgm_wallet_receivers')->insert([
        'company_id' => $i + 1,
        'receiver_key' => $key,
        'token_hash' => hash('sha256', $i === 0 ? $token : Str::random(64)),
        'enabled' => true,
    ]);
}
$notice = [
    'provider' => 'plin',
    'event_id' => (string) Str::uuid(),
    'occurred_at' => '2026-12-12T14:00:00-05:00',
    'amount_minor' => 6000,
    'currency' => 'PEN',
    'operation_reference' => 'PLIN-TEST-01',
];

$send = static function (string $key, string $bearer, array $payload) use ($kernel): array {
    $request = Request::create('/api/v1/payment-gateway-manager/notifications/'.$key, 'POST', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$bearer,
    ], json_encode($payload, JSON_THROW_ON_ERROR));
    $response = $kernel->handle($request);

    return [$response->getStatusCode(), json_decode($response->getContent(), true)];
};
$expect = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$expect($send($second, $token, $notice)[0] === 401, 'Tenant A token must not work on tenant B.');
$expect($send($first, $token, [...$notice, 'currency' => 'USD'])[0] === 422, 'Reject currency other than PEN.');
[$code, $body] = $send($first, $token, $notice);
$expect($code === 202 && ($body['status'] ?? null) === 'accepted' && ($body['payment_state'] ?? null) === 'review', 'Plin must be acknowledged as queued for review. HTTP '.$code);
$expect($send($first, $token, $notice)[0] === 202, 'Identical retry must be acknowledged.');
$expect($send($first, $token, [...$notice, 'amount_minor' => 5000])[0] === 409, 'Reject event id reused with a different amount.');
$expect(DB::table('pgm_plin_review_notices')->count() === 1, 'Retry must not create duplicate rows.');

$yape = [...$notice, 'provider' => 'yape', 'event_id' => (string) Str::uuid(), 'payment_code' => '031'];
$expect($send($first, $token, [...$yape, 'payment_code' => 'invalid'])[0] === 422, 'Reject invalid Yape code.');
[$code, $body] = $send($first, $token, $yape);
$expect($code === 202 && ($body['payment_state'] ?? null) === 'received', 'A Yape notice without an invoice match must only be received. HTTP '.$code);
$storedYape = DB::table('pgm_yape_payment_notices')->where('id', $yape['event_id'])->first();
$expect($storedYape && (int) $storedYape->company_id === 1 && $storedYape->status === 'pending', 'Yape notice must be scoped to its receiver.');
DB::table('pgm_wallet_receivers')->where('company_id', 1)->update(['enabled' => false]);
$expect($send($first, $token, $notice)[0] === 404, 'Disabled receiver must not accept events.');

echo "Wallet webhook smoke test passed.\n";
