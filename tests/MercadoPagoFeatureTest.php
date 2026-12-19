<?php

namespace Modules\PaymentGatewayManager\Tests;

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\User;
use App\Platform\Operations\Installation\Http\Middleware\EnsureInstalled;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\PaymentGatewayManager\PollMercadoPagoOrders;
use Modules\PaymentGatewayManager\Providers\PaymentGatewayManagerServiceProvider;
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
        if (! Schema::hasColumn(MercadoPagoService::CHECKOUTS, 'order_id')) {
            (require __DIR__.'/../database/migrations/2026_12_12_010002_add_order_id_to_mercado_pago_checkouts.php')->up();
        }
        if (! Schema::hasColumn(MercadoPagoService::CHECKOUTS, 'next_poll_at')) {
            (require __DIR__.'/../database/migrations/2026_12_16_010001_add_mercado_pago_order_polling.php')->up();
        }
        if (! Schema::hasTable('pgm_yape_demo_payments')) {
            (require __DIR__.'/../database/migrations/2026_12_02_000004_create_yape_demo_payments.php')->up();
        }
        if (! Route::has('pgm.mercado-pago.callback')) {
            $this->app[\Illuminate\Contracts\Console\Kernel::class]->registerCommand($this->app->make(PollMercadoPagoOrders::class));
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

    #[\PHPUnit\Framework\Attributes\TestWith([['live_mode' => false], null, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([[], '391087', true])]
    #[\PHPUnit\Framework\Attributes\TestWith([[], '451129', false])]
    #[\PHPUnit\Framework\Attributes\TestWith([[], null, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([['live_mode' => true], '391087', false])]
    #[\PHPUnit\Framework\Attributes\TestWith([['live_mode' => null], '391087', false])]
    #[\PHPUnit\Framework\Attributes\TestWith([[], '391087', true, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([['live_mode' => true], '391087', true, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([['live_mode' => true], '451129', false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([['live_mode' => null], '391087', false, true])]
    public function test_only_owner_can_start_and_state_is_one_time_and_tokens_are_encrypted(array $mode, ?string $sandboxSellerId, bool $accepted, bool $ordersOAuth = false): void
    {
        $this->seed(DatabaseSeeder::class);
        $owner = User::factory()->create(['role' => 'user']);
        $other = User::factory()->create(['role' => 'user']);
        $company = Company::factory()->create(['owner_id' => $owner->id]);
        $otherCompany = Company::factory()->create(['owner_id' => $other->id]);
        $owner->companies()->attach([$company->id, $otherCompany->id]);

        config(['pgm-mercado-pago.sandbox_orders_oauth' => $ordersOAuth]);
        Sanctum::actingAs($owner);
        $this->withHeader('company', (string) $otherCompany->id)->postJson(self::API.'/connect')->assertForbidden();
        if ($ordersOAuth) {
            $this->withHeader('company', (string) $company->id)->postJson(self::API.'/connect')->assertServiceUnavailable();
        }
        config(['pgm-mercado-pago.sandbox_seller_id' => $sandboxSellerId]);
        $this->withHeader('company', (string) $company->id)->getJson(self::API.'/settings')->assertJson(['configured' => true, 'connected' => false, 'environment' => 'test']);
        $result = $this->postJson(self::API.'/connect')->assertOk()->json('authorization_url');
        $this->assertStringStartsWith('https://auth.mercadopago.com.pe/authorization?', $result);
        parse_str(parse_url($result, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertArrayNotHasKey('client_secret', $query);

        Http::fake(['https://api.mercadopago.com/oauth/token' => Http::response([
            'user_id' => 391087, 'expires_in' => 9999,
            'access_token' => 'fixture-private-access', 'refresh_token' => 'fixture-private-refresh',
        ] + $mode)]);
        $callback = self::CALLBACK.'?'.http_build_query(['state' => $query['state'], 'code' => 'fixture-code']);
        Sanctum::actingAs($other);
        $this->get($callback)->assertForbidden();
        Sanctum::actingAs($owner);
        $this->get($callback)->assertRedirect('/admin/settings/payment-gateway-manager?mercado_pago='.($accepted ? 'connected' : 'error'));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => ($request['test_token'] ?? null) === ($ordersOAuth ? null : 'true') && filled($request['code_verifier']));
        if (! $accepted) {
            $this->assertDatabaseCount(MercadoPagoService::CONNECTIONS, 0);
            $this->get($callback)->assertForbidden();
            return;
        }
        $row = DB::table(MercadoPagoService::CONNECTIONS)->where('company_id', $company->id)->first();
        $this->assertFalse((bool) $row->live);
        $this->assertNotSame('fixture-private-access', $row->access_token);
        $this->assertSame('fixture-private-access', Crypt::decryptString($row->access_token));
        $this->assertSame('fixture-private-refresh', Crypt::decryptString($row->refresh_token));
        $this->get($callback)->assertForbidden();
        $this->getJson(self::API.'/settings')->assertJson(['connected' => true, 'merchant_id' => '391087']);
        $this->deleteJson(self::API.'/connection')->assertOk()->assertJson(['connected' => false]);
    }

    public function test_sandbox_oauth_logs_only_allowlisted_failure_metadata(): void
    {
        $this->seed(DatabaseSeeder::class);
        $owner = User::factory()->create(['role' => 'user']);
        $company = Company::factory()->create(['owner_id' => $owner->id]);
        $owner->companies()->attach($company->id);
        Sanctum::actingAs($owner);
        $this->withHeader('company', (string) $company->id);
        $url = $this->postJson(self::API.'/connect')->assertOk()->json('authorization_url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        Log::spy();
        Http::fake(['https://api.mercadopago.com/oauth/token' => Http::response([
            'error' => 'invalid_client', 'error_description' => 'should-never-appear-in-log',
        ], 401)]);

        $this->get(self::CALLBACK.'?'.http_build_query(['state' => $query['state'], 'code' => 'fixture-code']))
            ->assertRedirect('/admin/settings/payment-gateway-manager?mercado_pago=error');
        Log::shouldHaveReceived('warning')->once()->with('Mercado Pago sandbox OAuth exchange rejected', [
            'http_status' => 401, 'provider_error' => 'invalid_client',
        ]);
        $this->assertDatabaseCount(MercadoPagoService::CONNECTIONS, 0);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([['error' => 'access_denied'], 'access_denied', false])]
    #[\PHPUnit\Framework\Attributes\TestWith([['error' => 'private-raw-value', 'code' => 'private-code'], 'other', true])]
    #[\PHPUnit\Framework\Attributes\TestWith([[], 'missing', false])]
    public function test_incomplete_sandbox_oauth_callback_logs_only_safe_metadata(array $params, string $error, bool $hasCode): void
    {
        $this->seed(DatabaseSeeder::class);
        $owner = User::factory()->create(['role' => 'user']);
        $company = Company::factory()->create(['owner_id' => $owner->id]);
        $owner->companies()->attach($company->id);
        config(['pgm-mercado-pago.sandbox_preferences' => true, 'pgm-mercado-pago.sandbox_seller_id' => '391087']);
        Sanctum::actingAs($owner);
        $url = $this->withHeader('company', (string) $company->id)->postJson(self::API.'/connect')->assertOk()->json('authorization_url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $callback = self::CALLBACK.'?'.http_build_query($params + [
            'state' => $query['state'], 'error_description' => 'private-raw-description',
        ]);

        Log::spy();
        Http::fake();

        $this->get($callback)->assertRedirect('/admin/settings/payment-gateway-manager?mercado_pago=cancelled');
        $this->get($callback)->assertForbidden();
        Log::shouldHaveReceived('warning')->once()->with('Mercado Pago sandbox OAuth callback incomplete', [
            'company_id' => (int) $company->id, 'flow' => 'preferences', 'provider_error' => $error, 'has_code' => $hasCode,
        ]);
        Http::assertNothingSent();
        $this->assertDatabaseCount(MercadoPagoService::CONNECTIONS, 0);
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

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true, true])]
    public function test_approved_order_is_checked_and_recorded_once_for_the_right_merchant(bool $live, bool $direct = false, bool $sandboxAccounting = false): void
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
        config(['pgm-mercado-pago.live' => $live]);
        DB::table(MercadoPagoService::CONNECTIONS)->insert([
            'company_id' => $company->id, 'merchant_id' => '391087', 'live' => $live,
            'access_token' => Crypt::encryptString('fixture-live-only'), 'refresh_token' => Crypt::encryptString('fixture-live-refresh'),
            'expires_at' => now()->addDay(),
        ]);
        $invoice->customer()->update(['email' => 'buyer@example.com']);
        $orderId = ($live ? 'ORD' : 'ORDTST').str_repeat('A', 26);
        $ordersUrl = 'https://api.mercadopago.com/v1/orders';
        $checkoutUrl = 'https://www.mercadopago.com.pe/checkout/v1/redirect?order_id='.$orderId;
        $appId = '55001';
        $controlId = 'ORDTST'.str_repeat('B', 26);
        $control = [
            'id' => $controlId, 'user_id' => '391087', 'type' => 'online', 'currency' => 'PEN',
            'status' => 'processed', 'status_detail' => 'accredited', 'integration_data' => ['application_id' => $appId],
        ];
        if ($direct) {
            config([
                'pgm-mercado-pago.sandbox_orders_app_id' => $appId,
                'pgm-mercado-pago.sandbox_direct_orders' => true,
                'pgm-mercado-pago.sandbox_access_token' => 'fixture-direct-test',
                'pgm-mercado-pago.sandbox_control_order_id' => $controlId,
            ]);
        }
        $token = $direct ? 'fixture-direct-test' : 'fixture-live-only';
        Http::fake([
            $ordersUrl.'/'.$controlId => Http::sequence()
                ->push(array_replace($control, ['integration_data' => ['application_id' => '99901']]))
                ->push($control),
            $ordersUrl => function ($request) use ($orderId, $checkoutUrl, $token, $appId) {
                $this->assertSame($token, substr($request->header('Authorization')[0], 7));
                $this->assertSame($request['external_reference'], $request->header('X-Idempotency-Key')[0]);
                $this->assertSame('60.00', $request['total_amount']);
                $this->assertSame('buyer@example.com', $request['payer']['email']);
                $this->assertArrayNotHasKey('marketplace_fee', $request->data());

                return Http::response([
                    'id' => $orderId, 'checkout_url' => $checkoutUrl, 'user_id' => '391087',
                    'external_reference' => $request['external_reference'], 'currency' => 'PEN', 'total_amount' => '60.00',
                    'integration_data' => ['application_id' => $appId],
                ], 201);
            },
        ]);
        Sanctum::actingAs($owner);
        $checkoutPath = self::API.'/invoices/'.$invoice->id.'/checkout';
        if (! $live) {
            config(['pgm-mercado-pago.sandbox_orders_oauth' => true, 'pgm-mercado-pago.sandbox_seller_id' => '451129']);
            $this->withHeader('company', (string) $company->id)->postJson($checkoutPath)->assertConflict();
            Http::assertNothingSent();
            config(['pgm-mercado-pago.sandbox_seller_id' => '391087']);
        }
        if ($direct) {
            $this->withHeader('company', (string) $company->id)->postJson($checkoutPath)->assertStatus(502);
            Http::assertSentCount(1);
            Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer '.$token));
        }
        $available = 'invoiceshelf.invoice.customer-checkout-available';
        if (! Event::hasListeners($available)) {
            (new PaymentGatewayManagerServiceProvider($this->app))->boot();
        }
        $draft = clone $invoice;
        $draft->status = \App\Domains\Sales\Models\Invoice::STATUS_DRAFT;
        $this->assertNull(Event::until($available, [$draft, false]));
        $this->assertTrue(Event::until($available, [$draft, true]));
        $this->assertTrue(Event::until($available, [$invoice, false]));
        $this->assertSame($checkoutUrl, Event::until('invoiceshelf.invoice.start-customer-checkout', [$invoice]));
        $this->withHeader('company', (string) $company->id)->postJson($checkoutPath)->assertOk()
            ->assertJson(['checkout_url' => $checkoutUrl]);
        Http::assertSentCount($direct ? 3 : 1);
        $checkout = DB::table(MercadoPagoService::CHECKOUTS)->where('invoice_id', $invoice->id)->first();
        $this->assertSame($orderId, $checkout->order_id);

        $approved = [
            'id' => $orderId, 'type' => 'online', 'user_id' => '391087', 'external_reference' => $checkout->reference,
            'status' => 'processed', 'status_detail' => 'accredited', 'currency' => 'PEN',
            'total_amount' => '60.00', 'total_paid_amount' => '60.00',
            'transactions' => ['payments' => [
                ['id' => 'PAYREJECTED', 'status' => 'failed', 'status_detail' => 'rejected'],
                ['id' => 'PAYACCREDITED', 'status' => 'processed', 'status_detail' => 'accredited',
                    'payment_method' => ['id' => 'account_money', 'type' => 'account_money']],
            ]],
            'integration_data' => ['application_id' => $appId],
        ];
        Http::fake([$ordersUrl.'/'.$orderId => Http::sequence()
            ->push(array_replace($approved, ['external_reference' => 'another-invoice']))
            ->push(array_replace($approved, ['user_id' => '451129']))
            ->push(array_replace($approved, ['status' => 'processing']), $live ? 200 : 503)
            ->push($approved)
            ->push($approved)
            ->push($sandboxAccounting ? $approved : array_replace($approved, ['status_detail' => 'partially_refunded']))
            ->push($approved)
            ->push($approved)]);
        $signature = hash_hmac('sha256', 'id:'.strtolower($orderId).';request-id:req-001;ts:1797000010;', 'fixture-signing-secret');
        $url = self::API.'/notifications?data.id='.$orderId;
        $body = ['type' => 'order', 'user_id' => 391087];
        $headers = ['x-request-id' => 'req-001', 'x-signature' => 'ts=1797000010,v1='.$signature];
        $this->postJson($url, $body, array_replace($headers, ['x-request-id' => 'req-invalid']))->assertUnauthorized();
        Http::assertNothingSent();
        $this->postJson($url, $body, $headers)->assertOk();
        $this->postJson($url, $body, $headers)->assertOk();
        if ($live) {
            $this->postJson($url, $body, $headers)->assertOk();
            $this->assertSame(6000, (int) $invoice->fresh()->due_amount);
            $this->postJson($url, $body, $headers)->assertOk();
        } else {
            $this->artisan('pgm:mercado-pago-poll-orders')->expectsOutput('Orders queried: 0')->assertSuccessful();
            config(['pgm-mercado-pago.poll_orders' => true]);
            $this->artisan('pgm:mercado-pago-poll-orders')->expectsOutput('Orders queried: 1')->assertSuccessful();
            $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, ['order_id' => $orderId, 'status' => 'pending', 'poll_attempts' => 1]);
            $this->artisan('pgm:mercado-pago-poll-orders')->expectsOutput('Orders queried: 0')->assertSuccessful();
            $this->travel(1)->minutes();
            $this->artisan('pgm:mercado-pago-poll-orders')->expectsOutput('Orders queried: 1')->assertSuccessful();
            $this->travelBack();
            $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, ['order_id' => $orderId, 'status' => 'test_verified']);
            $this->artisan('pgm:mercado-pago-poll-orders')->expectsOutput('Orders queried: 0')->assertSuccessful();
        }
        $this->postJson($url, $body, $headers)->assertOk();
        if (! $live) {
            $this->assertSame(6000, (int) $invoice->fresh()->due_amount);
            $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, [
                'order_id' => $orderId, 'status' => 'test_verified', 'payment_id' => null,
            ]);
            $this->assertSame(0, \App\Domains\Receivables\Models\Payment::query()->where('notes', 'Mercado Pago: '.$orderId)->count());
            $this->postJson($checkoutPath)->assertConflict();
            $this->assertSame(1, DB::table(MercadoPagoService::CHECKOUTS)->where('invoice_id', $invoice->id)->count());
            if ($sandboxAccounting) {
                $setting = 'pgm-mercado-pago.sandbox_orders_accounting_company_id';
                config([$setting => (string) ($company->id + 1)]);
                $this->postJson($url, $body, $headers)->assertOk();
                $this->assertSame(6000, (int) $invoice->fresh()->due_amount);

                config([$setting => (string) $company->id]);
                $this->travel(3)->minutes();
                $this->artisan('pgm:mercado-pago-poll-orders')->expectsOutput('Orders queried: 1')->assertSuccessful();
                $this->postJson($url, $body, $headers)->assertOk();
                $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, ['order_id' => $orderId, 'status' => 'paid']);
                $this->assertSame(0, (int) $invoice->fresh()->due_amount);
                $payments = \App\Domains\Receivables\Models\Payment::query()->where('notes', 'Mercado Pago: '.$orderId)->get();
                $this->assertCount(1, $payments);
                if (Schema::hasColumn($payments->sole()->getTable(), 'payment_source')) {
                    $this->assertDatabaseHas($payments->sole()->getTable(), [
                        'id' => $payments->sole()->id,
                        'payment_source' => 'gateway',
                        'payment_processor' => 'mercado_pago',
                        'provider_transaction_id' => 'PAYACCREDITED',
                        'payment_method_code' => 'account_money',
                        'payment_method_type' => 'account_money',
                    ]);
                }
                $this->assertDatabaseHas(\App\Domains\Receivables\Models\PaymentMethod::class, [
                    'id' => $payments->sole()->payment_method_id,
                    'name' => 'Mercado Pago (prueba)',
                    'company_id' => $company->id,
                ]);
            }

            return;
        }

        $this->assertSame(0, (int) $invoice->fresh()->due_amount);
        $this->assertSame(1, \App\Domains\Receivables\Models\Payment::query()->where('company_id', $company->id)->where('notes', 'Mercado Pago: '.$orderId)->count());
        $this->postJson($url, $body, $headers)->assertOk();
        $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, ['order_id' => $orderId, 'status' => 'review']);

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
        $this->postJson(self::API.'/notifications?data.id=4413', ['type' => 'payment', 'user_id' => 391087], [
            'x-request-id' => 'req-002', 'x-signature' => 'ts=1797000010,v1='.$wrongAmountSignature,
        ])->assertOk();
        $this->assertSame(6900, (int) $otherInvoice->fresh()->due_amount);
        $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, ['reference' => $reference, 'status' => 'review', 'payment_id' => null]);
    }

    public function test_sandbox_preferences_uses_seller_oauth_and_verifies_payment_without_booking_it(): void
    {
        $this->seed(DatabaseSeeder::class);
        $owner = User::query()->where('email', 'admin@invoiceshelf.com')->firstOrFail();
        $company = $owner->companies()->firstOrFail();
        $pen = \App\Domains\Money\Models\Currency::query()->where('code', 'PEN')->firstOrFail();
        config(['pgm-mercado-pago.sandbox_preferences' => true, 'pgm-mercado-pago.sandbox_seller_id' => '391087']);
        \App\Domains\Accounts\Models\CompanySetting::setSettings(['currency' => $pen->id], (int) $company->id);
        $invoice = \App\Domains\Sales\Models\Invoice::factory()->create([
            'company_id' => $company->id, 'currency_id' => $pen->id,
            'status' => \App\Domains\Sales\Models\Invoice::STATUS_SENT,
            'total' => 1000, 'due_amount' => 1000, 'base_due_amount' => 1000, 'exchange_rate' => 1,
        ]);
        $invoice->customer()->update(['email' => 'buyer@testuser.com']);
        DB::table(MercadoPagoService::CONNECTIONS)->insert([
            'company_id' => $company->id, 'merchant_id' => '391087', 'live' => false,
            'access_token' => Crypt::encryptString('fixture-seller-oauth'), 'refresh_token' => Crypt::encryptString('fixture-refresh-token'),
            'expires_at' => now()->addDay(),
        ]);
        $url = 'https://www.mercadopago.com.pe/mpe/checkout/start?pref_id=391087-fixture';
        Http::fake(['https://api.mercadopago.com/checkout/preferences' => function ($request) use ($url) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer fixture-seller-oauth'));
            $this->assertSame('PEN', $request['items'][0]['currency_id']);
            $this->assertEquals(10, $request['items'][0]['unit_price']);

            return Http::response([
                'id' => '391087-fixture', 'collector_id' => 391087,
                'external_reference' => $request['external_reference'], 'init_point' => $url,
            ], 201);
        }]);
        Sanctum::actingAs($owner);
        $path = self::API.'/invoices/'.$invoice->id.'/checkout';
        $previous = str_repeat('C', 36);
        DB::table(MercadoPagoService::CHECKOUTS)->insert([
            'reference' => $previous, 'invoice_id' => $invoice->id, 'company_id' => $company->id,
            'merchant_id' => '391087', 'status' => 'pending', 'amount_minor' => 1000, 'live' => false,
            'order_id' => 'ORDTST'.str_repeat('A', 26), 'expires_at' => now()->subDay(),
        ]);
        $this->withHeader('company', (string) $company->id)->postJson($path)->assertConflict();
        Http::assertNothingSent();
        DB::table(MercadoPagoService::CHECKOUTS)->where('reference', $previous)->update(['status' => 'review']);
        $this->postJson($path)->assertOk()->assertJson(['checkout_url' => $url]);
        $this->postJson($path)->assertOk()->assertJson(['checkout_url' => $url]);
        Http::assertSentCount(1);
        $checkout = DB::table(MercadoPagoService::CHECKOUTS)->where('preference_id', '391087-fixture')->first();
        $approved = [
            'id' => 4419, 'external_reference' => $checkout->reference, 'collector_id' => 391087,
            'live_mode' => false, 'status' => 'approved', 'transaction_amount' => '10.00', 'currency_id' => 'PEN',
        ];
        Http::fake(['https://api.mercadopago.com/v1/payments/4419' => Http::sequence()
            ->push(array_replace($approved, ['live_mode' => true]))->push($approved)->push($approved)]);
        $webhook = self::API.'/notifications?data.id=4419';
        $body = ['type' => 'payment', 'user_id' => 391087];
        $signature = hash_hmac('sha256', 'id:4419;request-id:req-004;ts:1797000010;', 'fixture-signing-secret');
        $headers = ['x-request-id' => 'req-004', 'x-signature' => 'ts=1797000010,v1='.$signature];
        $this->postJson($webhook, $body, array_replace($headers, ['x-request-id' => 'invalid']))->assertUnauthorized();
        Http::assertNothingSent();
        $this->postJson($webhook, $body, $headers)->assertOk();
        $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, ['reference' => $checkout->reference, 'status' => 'pending']);
        $this->postJson($webhook, $body, $headers)->assertOk();
        $this->postJson($webhook, $body, $headers)->assertOk();
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer fixture-seller-oauth'));
        $this->assertSame(1000, (int) $invoice->fresh()->due_amount);
        $this->assertDatabaseHas(MercadoPagoService::CHECKOUTS, [
            'reference' => $checkout->reference, 'status' => 'test_verified', 'provider_payment_id' => '4419', 'payment_id' => null,
        ]);
        $this->assertSame(1, DB::table(MercadoPagoService::CHECKOUTS)->where('invoice_id', $invoice->id)->where('status', 'test_verified')->count());
        $this->postJson($path)->assertConflict();
    }
}
