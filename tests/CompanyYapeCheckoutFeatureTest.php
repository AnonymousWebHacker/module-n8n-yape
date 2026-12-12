<?php

namespace Modules\PaymentGatewayManager\Tests;

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Money\Models\Currency;
use App\Domains\Sales\Models\Invoice;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\PaymentGatewayManager\YapeDemoPayment;
use Tests\TestCase;

final class CompanyYapeCheckoutFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_checkout_does_not_follow_a_replaced_qr(): void
    {
        $this->seed(DatabaseSeeder::class);
        if (!Schema::hasTable('pgm_wallet_receivers')) {
            foreach ([
                '2026_12_02_000002_create_yape_pilot_settings.php',
                '2026_12_02_000004_create_yape_demo_payments.php',
                '2026_12_04_000005_add_explicit_demo_to_yape_demo_payments.php',
                '2026_12_07_000006_add_reconciliation_status_to_yape_checkouts.php',
                '2026_12_12_000010_create_company_wallet_receivers.php',
                '2026_12_12_000030_bind_company_yape_checkout_to_qr.php',
                '2026_12_12_010001_create_mercado_pago_tables.php',
            ] as $file) {
                (require __DIR__.'/../database/migrations/'.$file)->up();
            }
        }
        if (!Route::has('pgm.yape.checkout.show')) {
            require __DIR__.'/../routes/yape.php';
        }
        if (!Route::has('pgm.yape.checkout.create')) {
            require __DIR__.'/../routes/wallet-checkout.php';
            Route::getRoutes()->refreshNameLookups();
        }

        $company = User::query()->findOrFail(1)->companies()->firstOrFail();
        $owner = User::factory()->create(['role' => 'user']);
        $company->forceFill(['owner_id' => $owner->id])->save();
        $owner->companies()->syncWithoutDetaching([$company->id]);
        $currency = Currency::query()->where('code', 'PEN')->firstOrFail();
        CompanySetting::setSettings([
            'currency' => $currency->id,
            'module.payment-gateway-manager.yape_qr' => 'data:image/png;base64,QUJD',
        ], $company->id);
        $invoice = Invoice::factory()->sent()->create([
            'company_id' => $company->id, 'currency_id' => $currency->id, 'total' => 6000,
            'due_amount' => 6000, 'recurring_invoice_id' => null,
        ]);
        $path = '/api/v1/payment-gateway-manager/yape/invoices/'.$invoice->id.'/checkout';
        $receiverKey = Str::random(48);
        DB::table('pgm_wallet_receivers')->insert([
            'company_id' => $company->id, 'receiver_key' => $receiverKey,
            'enabled' => true, 'token_hash' => hash('sha256', 'fixture-only'),
        ]);
        Sanctum::actingAs($owner);
        $this->withHeader('company', (string) $company->id);
        $link = $this->postJson($path)->assertOk()->json('checkout_url');
        $this->postJson($path)->assertOk()->assertJsonPath('checkout_url', $link);
        $this->assertSame(hash('sha256', 'data:image/png;base64,QUJD'), YapeDemoPayment::query()->firstOrFail()->qr_binding);
        $this->assertNull($invoice->fresh()->payment_link);
        CompanySetting::setSettings(['module.payment-gateway-manager.yape_qr' => 'data:image/png;base64,REVG'], $company->id);
        $this->get(parse_url($link, PHP_URL_PATH))->assertGone();
        $nextLink = $this->postJson($path)->assertOk()->json('checkout_url');
        $this->assertNotSame($link, $nextLink);
        $newPath = parse_url($nextLink, PHP_URL_PATH);
        DB::table('pgm_wallet_receivers')->where('company_id', $company->id)->update(['enabled' => false]);
        $this->get($newPath)->assertGone();
        DB::table('pgm_wallet_receivers')->where('company_id', $company->id)->update(['enabled' => true]);

        $payload = [
            'provider' => 'yape', 'event_id' => (string) Str::uuid(), 'occurred_at' => now()->addSecond()->toIso8601String(),
            'amount_minor' => 6000, 'currency' => 'PEN', 'payment_code' => '047',
        ];
        $noticeUrl = '/api/v1/payment-gateway-manager/notifications/'.$receiverKey;
        $headers = ['Authorization' => 'Bearer fixture-only'];
        $this->postJson($noticeUrl, $payload, $headers)->assertAccepted()->assertJsonPath('payment_state', 'received');
        $this->postJson($newPath, ['code' => '047'])->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertSame(0, (int) $invoice->fresh()->due_amount);
        $this->postJson($noticeUrl, $payload, $headers)->assertAccepted();
        $this->assertDatabaseCount(\App\Domains\Receivables\Models\Payment::class, 1);

    }
}
