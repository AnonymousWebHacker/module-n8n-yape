<?php

namespace Modules\PaymentGatewayManager\Tests;

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\User;
use App\Platform\Operations\Installation\Http\Middleware\EnsureInstalled;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\PaymentGatewayManager\Support\MercadoPagoService;
use Tests\TestCase;

final class MercadoPagoFeatureTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/payment-gateway-manager/mercado-pago';
    private const CALLBACK = '/payment-gateways/mercado-pago/callback';

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable(MercadoPagoService::STATES)) {
            (require __DIR__.'/../database/migrations/2026_12_12_010001_create_mercado_pago_tables.php')->up();
        }
        if (! Schema::hasTable('pgm_yape_demo_payments')) {
            (require __DIR__.'/../database/migrations/2026_12_02_000004_create_yape_demo_payments.php')->up();
        }
        if (! Route::has('pgm.mercado-pago.callback')) {
            require __DIR__.'/../routes/mercado-pago.php';
        }
        config(['pgm-mercado-pago' => [
            'client_id' => 'fixture-client', 'client_secret' => 'fixture-secret',
            'redirect_uri' => 'https://saldar.test'.self::CALLBACK,
            'webhook_secret' => 'fixture-signing-secret', 'live' => false, 'pkce' => true,
        ]]);
        Http::preventStrayRequests();
    }

    public function test_company_gateway_page_and_settings_require_ownership(): void
    {
        if (! Route::has('pgm.company.settings')) {
            require __DIR__.'/../routes/yape.php';
        }
        if (! Schema::hasTable('pgm_wallet_receivers')) {
            (require __DIR__.'/../database/migrations/2026_12_12_000010_create_company_wallet_receivers.php')->up();
        }

        $this->seed(DatabaseSeeder::class);
        $owner = User::factory()->create(['role' => 'user']);
        $member = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'super admin']);
        $company = Company::factory()->create(['owner_id' => $owner->id]);
        $other = Company::factory()->create(['owner_id' => $member->id]);
        $owner->companies()->attach([$company->id, $other->id]);
        $admin->companies()->attach($company->id);
        $member->companies()->attach($company->id);
        $this->withoutMiddleware(EnsureInstalled::class);

        $page = '/admin/settings/payment-gateway-manager';
        $settings = '/api/v1/payment-gateway-manager/notifications/settings';

        $this->actingAs($admin)->get($page)->assertForbidden();
        Sanctum::actingAs($admin);
        $this->withHeader('company', (string) $company->id)->getJson($settings)->assertForbidden();
        Sanctum::actingAs($member);
        $this->getJson($settings)->assertForbidden();
        $this->putJson($settings, ['enabled' => false])->assertForbidden();
        $this->getJson('/api/v1/payment-gateway-manager/notifications/review')->assertForbidden();
        Sanctum::actingAs($owner);
        $this->getJson($settings)->assertOk();
        $this->withHeader('company', (string) $other->id)->getJson($settings)->assertForbidden();
    }

    public function test_only_owner_can_start_and_state_is_one_time_and_tokens_are_encrypted(): void
    {
        $this->seed(DatabaseSeeder::class);
        $owner = User::factory()->create(['role' => 'user']);
        $other = User::factory()->create(['role' => 'user']);
        $company = Company::factory()->create(['owner_id' => $owner->id]);
        $otherCompany = Company::factory()->create(['owner_id' => $other->id]);
        $owner->companies()->attach([$company->id, $otherCompany->id]);

        Sanctum::actingAs($owner);
        $this->withHeader('company', (string) $otherCompany->id)->postJson(self::API.'/connect')->assertForbidden();
        $this->withHeader('company', (string) $company->id)->getJson(self::API.'/settings')->assertJson(['configured' => true, 'connected' => false, 'environment' => 'test']);
        $result = $this->postJson(self::API.'/connect')->assertOk()->json('authorization_url');
        $this->assertStringStartsWith('https://auth.mercadopago.com.pe/authorization?', $result);
        parse_str(parse_url($result, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertArrayNotHasKey('client_secret', $query);

        Http::fake(['https://api.mercadopago.com/oauth/token' => Http::response([
            'user_id' => 391087, 'live_mode' => false, 'expires_in' => 9999,
            'access_token' => 'fixture-private-access', 'refresh_token' => 'fixture-private-refresh',
        ])]);
        $callback = self::CALLBACK.'?'.http_build_query(['state' => $query['state'], 'code' => 'fixture-code']);
        Sanctum::actingAs($other);
        $this->get($callback)->assertForbidden();
        Sanctum::actingAs($owner);
        $this->get($callback)->assertRedirect('/admin/settings/payment-gateway-manager?mercado_pago=connected');
        $row = DB::table(MercadoPagoService::CONNECTIONS)->where('company_id', $company->id)->first();
        $this->assertNotSame('fixture-private-access', $row->access_token);
        $this->assertSame('fixture-private-access', Crypt::decryptString($row->access_token));
        $this->assertSame('fixture-private-refresh', Crypt::decryptString($row->refresh_token));
        $this->get($callback)->assertForbidden();
        $this->getJson(self::API.'/settings')->assertJson(['connected' => true, 'merchant_id' => '391087']);
        $this->deleteJson(self::API.'/connection')->assertOk()->assertJson(['connected' => false]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['test_token'] === 'true' && filled($request['code_verifier']));
    }

    public function test_notification_requires_valid_signature_and_test_mode_does_not_fetch_payment(): void
    {
        Http::fake();
        $payload = ['type' => 'payment', 'user_id' => 391087];
        $url = self::API.'/notifications?data.id=4412';
        $signature = hash_hmac('sha256', 'id:4412;request-id:req-001;ts:1797000010;', 'fixture-signing-secret');
        $this->postJson($url, $payload, ['x-request-id' => 'req-001', 'x-signature' => 'ts=1797000010,v1='.str_repeat('a', 64)])
            ->assertUnauthorized();
        $this->postJson($url, $payload, ['x-request-id' => 'req-001', 'x-signature' => 'ts=1797000010,v1='.$signature])
            ->assertOk()->assertJson(['status' => 'received']);
        Http::assertNothingSent();
    }

    public function test_approved_payment_is_checked_and_recorded_once_for_the_right_merchant(): void
    {
        $this->seed(DatabaseSeeder::class);
        $owner = User::query()->where('email', 'admin@invoiceshelf.com')->firstOrFail();
        $company = $owner->companies()->firstOrFail();
        $pen = \App\Domains\Money\Models\Currency::query()->where('code', 'PEN')->firstOrFail();
        \App\Domains\Accounts\Models\CompanySetting::setSettings(['currency' => $pen->id], (int) $company->id);
        $invoice = \App\Domains\Sales\Models\Invoice::factory()->create([
            'company_id' => $company->id, 'currency_id' => $pen->id,
            'status' => \App\Domains\Sales\Models\Invoice::STATUS_SENT,
            'total' => 6000, 'due_amount' => 6000, 'base_due_amount' => 6000, 'exchange_rate' => 1,
        ]);
        config(['pgm-mercado-pago.live' => true]);
        DB::table(MercadoPagoService::CONNECTIONS)->insert([
            'company_id' => $company->id, 'merchant_id' => '391087', 'live' => true,
            'access_token' => Crypt::encryptString('fixture-live-only'), 'refresh_token' => Crypt::encryptString('fixture-live-refresh'),
            'expires_at' => now()->addDay(),
        ]);
        Http::fake(['https://api.mercadopago.com/checkout/preferences' => Http::response([
            'id' => 'preference-1', 'init_point' => 'https://www.mercadopago.com.pe/checkout/v1/redirect?pref_id=preference-1',
        ])]);
        Sanctum::actingAs($owner);
        $this->withHeader('company', (string) $company->id)->postJson(self::API.'/invoices/'.$invoice->id.'/checkout')->assertOk()->assertJson([
            'checkout_url' => 'https://www.mercadopago.com.pe/checkout/v1/redirect?pref_id=preference-1',
        ]);
        $checkout = DB::table(MercadoPagoService::CHECKOUTS)->where('invoice_id', $invoice->id)->first();
        $this->assertSame(6000, (int) $checkout->amount_minor);

        Http::fake(['https://api.mercadopago.com/v1/payments/4412' => Http::sequence()
            ->push(['id' => 4412, 'collector_id' => 451129, 'external_reference' => $checkout->reference, 'status' => 'approved', 'live_mode' => true, 'currency_id' => 'PEN', 'transaction_amount' => 60])
            ->push(['id' => 4412, 'collector_id' => 391087, 'external_reference' => $checkout->reference, 'status' => 'pending', 'live_mode' => true, 'currency_id' => 'PEN', 'transaction_amount' => 60])
            ->push(['id' => 4412, 'collector_id' => 391087, 'external_reference' => $checkout->reference, 'status' => 'approved', 'live_mode' => true, 'currency_id' => 'PEN', 'transaction_amount' => 60])
            ->push(['id' => 4412, 'collector_id' => 391087, 'external_reference' => $checkout->reference, 'status' => 'approved', 'live_mode' => true, 'currency_id' => 'PEN', 'transaction_amount' => 60])]);
        $signature = hash_hmac('sha256', 'id:4412;request-id:req-001;ts:1797000010;', 'fixture-signing-secret');
        $url = self::API.'/notifications?data.id=4412';
        $body = ['type' => 'payment', 'user_id' => 391087];
        $headers = ['x-request-id' => 'req-001', 'x-signature' => 'ts=1797000010,v1='.$signature];
        $this->postJson($url, $body, $headers)->assertOk();
        $this->postJson($url, $body, $headers)->assertOk();
        $this->assertSame(6000, (int) $invoice->fresh()->due_amount);
        $this->postJson($url, $body, $headers)->assertOk();
        $this->postJson($url, $body, $headers)->assertOk();
        $this->assertSame(0, (int) $invoice->fresh()->due_amount);
        $this->assertSame(1, \App\Domains\Receivables\Models\Payment::query()->where('company_id', $company->id)->where('notes', 'Mercado Pago: 4412')->count());

        $otherInvoice = \App\Domains\Sales\Models\Invoice::factory()->create([
            'company_id' => $company->id, 'currency_id' => $pen->id,
            'status' => \App\Domains\Sales\Models\Invoice::STATUS_SENT,
            'total' => 6900, 'due_amount' => 6900, 'base_due_amount' => 6900, 'exchange_rate' => 1,
        ]);
        $reference = str_repeat('X', 48);
        DB::table(MercadoPagoService::CHECKOUTS)->insert([
            'invoice_id' => $otherInvoice->id, 'company_id' => $company->id, 'merchant_id' => '391087',
            'reference' => $reference, 'amount_minor' => 6900, 'live' => true, 'expires_at' => now()->addDay(),
        ]);
        Http::fake(['https://api.mercadopago.com/v1/payments/4413' => Http::response([
            'id' => 4413, 'collector_id' => 391087, 'external_reference' => $reference, 'status' => 'approved',
            'live_mode' => true, 'currency_id' => 'PEN', 'transaction_amount' => 68,
        ])]);
        $wrongAmountSignature = hash_hmac('sha256', 'id:4413;request-id:req-002;ts:1797000010;', 'fixture-signing-secret');
        $this->postJson(self::API.'/notifications?data.id=4413', $body, [
            'x-request-id' => 'req-002', 'x-signature' => 'ts=1797000010,v1='.$wrongAmountSignature,
        ])->assertOk();
        $this->assertSame(6900, (int) $otherInvoice->fresh()->due_amount);
        $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, ['reference' => $reference, 'status' => 'review', 'payment_id' => null]);
    }
}
