<?php

namespace Modules\PaymentGatewayManager\Support;

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Receivables\Application\PaymentService;
use App\Domains\Receivables\Contracts\PaymentNumberAssigner;
use App\Domains\Receivables\Models\Payment;
use App\Domains\Receivables\Models\PaymentMethod;
use App\Domains\Sales\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\PaymentGatewayManager\YapeDemoPayment;

final class MercadoPagoService
{
    public const CONNECTIONS = 'pgm_mp_connections';
    public const STATES = 'pgm_mp_oauth_states';
    public const CHECKOUTS = 'pgm_mp_checkouts';
    private const SANDBOX_PREFERENCE_PREFIX = 'sandbox-pref-';
    private const API = 'https://api.mercadopago.com';

    public function configured(): bool
    {
        $uri = parse_url((string) $this->setting('redirect_uri'));
        return filled($this->setting('client_id')) && filled($this->setting('client_secret'))
            && filled($this->setting('webhook_secret')) && is_array($uri)
            && ($uri['scheme'] ?? null) === 'https' && filled($uri['host'] ?? null)
            && ($uri['path'] ?? null) === '/payment-gateways/mercado-pago/callback'
            && ! isset($uri['query']) && ! isset($uri['fragment'])
            && ! isset($uri['user'])
            && (! ($this->sandboxOrdersOAuth() || $this->sandboxPreferences()) || $this->id($this->setting('sandbox_seller_id')) !== null)
            && (! $this->sandboxDirectOrders() || (
                $this->id($this->setting('sandbox_seller_id')) !== null
                && $this->id($this->setting('sandbox_orders_app_id')) !== null
                && filled($this->setting('sandbox_access_token'))
                && $this->validOrderId($this->setting('sandbox_control_order_id'))
            ));
    }

    public function live(): bool
    {
        return $this->setting('live') === true;
    }

    public function setting(string $name): mixed
    {
        return config('pgm-mercado-pago.'.$name);
    }

    private function sandboxDirectOrders(): bool
    {
        return ! $this->live() && ! $this->sandboxPreferences() && $this->setting('sandbox_direct_orders') === true;
    }

    private function sandboxOrdersOAuth(): bool
    {
        return ! $this->live() && ! $this->sandboxPreferences() && $this->setting('sandbox_orders_oauth') === true;
    }

    private function sandboxPreferences(): bool
    {
        return ! $this->live() && $this->setting('sandbox_preferences') === true;
    }

    public function oauthUrl(int $company, int $user): string
    {
        abort_unless($this->configured(), 503);
        $state = Str::random(64);
        $verifier = $this->setting('pkce') === true ? Str::random(80) : null;
        DB::table(self::STATES)->where('expires_at', '<', now())->delete();
        DB::table(self::STATES)->insert([
            'state_hash' => hash('sha256', $state), 'company_id' => $company, 'user_id' => $user,
            'expires_at' => now()->addMinutes(10), 'verifier' => $verifier === null ? null : Crypt::encryptString($verifier),
        ]);
        $query = [
            'response_type' => 'code', 'client_id' => (string) $this->setting('client_id'),
            'platform_id' => 'mp', 'state' => $state, 'redirect_uri' => $this->setting('redirect_uri'),
        ];
        if ($verifier !== null) {
            $query['code_challenge_method'] = 'S256';
            $query['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        }
        return 'https://auth.mercadopago.com.pe/authorization?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public function consumeState(string $state, int $user): object
    {
        abort_unless(preg_match('/\A[A-Za-z0-9]{64}\z/', $state), 403);
        return DB::transaction(function () use ($state, $user): object {
            $query = DB::table(self::STATES)->where('state_hash', hash('sha256', $state));
            $row = $query->lockForUpdate()->first();
            abort_unless($row && (int) $row->user_id === $user && Carbon::parse($row->expires_at)->isFuture(), 403);
            $query->delete();
            return $row;
        }, 3);
    }

    public function logIncompleteCallback(int $company, bool $hasCode, mixed $error): void
    {
        if ($this->live()) {
            return;
        }

        $knownErrors = [
            'access_denied', 'invalid_request', 'unauthorized_client', 'invalid_scope',
            'unsupported_response_type', 'server_error', 'temporarily_unavailable',
        ];
        Log::warning('Mercado Pago sandbox OAuth callback incomplete', [
            'company_id' => $company,
            'flow' => $this->sandboxPreferences() ? 'preferences' : 'orders',
            'provider_error' => in_array($error, $knownErrors, true) ? $error : ($error === null ? 'missing' : 'other'),
            'has_code' => $hasCode,
        ]);
    }

    public function connect(object $state, string $code, int $user): void
    {
        abort_unless($this->configured() && strlen($code) <= 512, 503);
        $values = [
            'grant_type' => 'authorization_code', 'code' => $code,
            'redirect_uri' => $this->setting('redirect_uri'),
        ];
        if (! $this->live() && ! $this->sandboxOrdersOAuth()) {
            $values['test_token'] = 'true';
        }
        if ($state->verifier !== null) {
            $values['code_verifier'] = Crypt::decryptString($state->verifier);
        }
        $token = $this->exchange($values);
        DB::transaction(function () use ($state, $token, $user): void {
            $company = Company::query()->lockForUpdate()->findOrFail($state->company_id);
            abort_unless((int) $company->owner_id === $user, 403);
            $previous = $this->connection((int) $company->id);
            abort_if($previous && (bool) $previous->live === $token['live'] && $previous->merchant_id !== $token['merchant_id'], 409, 'Desconecta la cuenta anterior antes de conectar otra.');
            abort_if(DB::table(self::CONNECTIONS)->where('merchant_id', $token['merchant_id'])->where('company_id', '!=', $company->id)->exists(), 409);
            DB::table(self::CONNECTIONS)->upsert([['company_id' => $company->id, 'created_at' => now()] + $token], ['company_id'], array_keys($token));
        }, 3);
    }

    public function disconnect(int $companyId, int $user): void
    {
        DB::transaction(function () use ($companyId, $user): void {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            abort_unless((int) $company->owner_id === $user, 403);
            DB::table(self::STATES)->where('company_id', $companyId)->delete();
            DB::table(self::CONNECTIONS)->where('company_id', $companyId)->delete();
            DB::table(self::CHECKOUTS)->where('company_id', $companyId)->where('status', 'pending')->update(['status' => 'review', 'updated_at' => now()]);
        }, 3);
    }

    public function connection(int $company): ?object
    {
        return DB::table(self::CONNECTIONS)->where('company_id', $company)->first();
    }

    private function exchange(array $data): array
    {
        $trace = ! $this->live() && $data['grant_type'] === 'authorization_code';
        try {
            $response = Http::asJson()->acceptJson()->timeout(8)->withOptions(['allow_redirects' => false])->post(self::API.'/oauth/token', [
                'client_id' => (string) $this->setting('client_id'), 'client_secret' => (string) $this->setting('client_secret'),
            ] + $data);
        } catch (\Illuminate\Http\Client\ConnectionException $exception) {
            if ($trace) {
                Log::warning('Mercado Pago sandbox OAuth transport failure');
            }
            throw $exception;
        }
        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload)) {
            if ($trace) {
                $error = is_array($payload) ? ($payload['error'] ?? null) : null;
                Log::warning('Mercado Pago sandbox OAuth exchange rejected', [
                    'http_status' => $response->status(),
                    'provider_error' => in_array($error, [
                        'invalid_client', 'invalid_grant', 'invalid_request', 'invalid_scope',
                        'unauthorized_client', 'unsupported_grant_type', 'invalid_token',
                        'bad_request', 'forbidden', 'not_found', 'internal_server_error',
                    ], true) ? $error : 'other_or_missing',
                ]);
            }
            abort(502, 'No se pudo autorizar la conexión.');
        }
        $merchant = $this->id($payload['user_id'] ?? null);
        $seconds = filter_var($payload['expires_in'] ?? null, FILTER_VALIDATE_INT);
        $mode = $payload['live_mode'] ?? null;
        $modeMissing = ! array_key_exists('live_mode', $payload);
        $matchesSandboxSeller = $merchant !== null && $merchant === $this->id($this->setting('sandbox_seller_id'));
        if ($this->sandboxOrdersOAuth()) {
            // Orders accepts standard OAuth credentials belonging to an official test seller.
            $validMode = $matchesSandboxSeller && ($modeMissing || is_bool($mode));
        } else {
            $validMode = $mode === $this->live()
                || ($modeMissing && ! $this->live() && ($data['test_token'] ?? null) === 'true' && $matchesSandboxSeller);
        }
        $hasAccessToken = is_string($payload['access_token'] ?? null) && strlen($payload['access_token']) >= 12;
        $hasRefreshToken = is_string($payload['refresh_token'] ?? null) && strlen($payload['refresh_token']) >= 12;
        $validExpiry = $seconds > 0 && $seconds <= 366 * 86400;
        if (! $merchant || ! $validExpiry || ! $validMode || ! $hasAccessToken || ! $hasRefreshToken) {
            if ($trace) {
                Log::warning('Mercado Pago sandbox OAuth response incompatible', [
                    'live_mode' => is_bool($mode) ? $mode : 'missing_or_invalid',
                    'merchant_valid' => (bool) $merchant,
                    'expiry_valid' => $validExpiry,
                    'has_access_token' => $hasAccessToken,
                    'has_refresh_token' => $hasRefreshToken,
                ]);
            }
            abort(502, 'Mercado Pago devolvió una autorización incompatible.');
        }
        return [
            'merchant_id' => $merchant, 'live' => $this->live(),
            'access_token' => Crypt::encryptString($payload['access_token']),
            'refresh_token' => Crypt::encryptString($payload['refresh_token']),
            'expires_at' => now()->addSeconds($seconds), 'updated_at' => now(),
        ];
    }

    private function access(int $company, string $merchant): string
    {
        abort_if($this->sandboxOrdersOAuth() && $merchant !== $this->id($this->setting('sandbox_seller_id')), 409);
        return DB::transaction(function () use ($company, $merchant): string {
            $query = DB::table(self::CONNECTIONS)->where('company_id', $company)->where('merchant_id', $merchant);
            $connection = $query->lockForUpdate()->first();
            abort_unless($connection && (bool) $connection->live === $this->live(), 409);
            if (Carbon::parse($connection->expires_at)->gt(now()->addMinute())) {
                return Crypt::decryptString($connection->access_token);
            }
            $values = ['grant_type' => 'refresh_token', 'refresh_token' => Crypt::decryptString($connection->refresh_token)];
            if (! $this->live() && ! $this->sandboxOrdersOAuth()) {
                $values['test_token'] = 'true';
            }
            $next = $this->exchange($values);
            abort_unless($next['merchant_id'] === $merchant, 502);
            $query->update($next);
            return Crypt::decryptString($next['access_token']);
        }, 3);
    }

    private function orderAccess(object $checkout): string
    {
        if (! $this->sandboxDirectOrders()) {
            return $this->access((int) $checkout->company_id, $checkout->merchant_id);
        }

        abort_unless($checkout->merchant_id === $this->id($this->setting('sandbox_seller_id')), 409);

        return (string) $this->setting('sandbox_access_token');
    }

    private function orderRequest(string $access): \Illuminate\Http\Client\PendingRequest
    {
        return Http::acceptJson()->withToken($access)->timeout(8)->withOptions(['allow_redirects' => false]);
    }

    private function matchesDirectOrderApp(array $order): bool
    {
        return ! $this->sandboxDirectOrders()
            || $this->id($order['integration_data']['application_id'] ?? null) === $this->id($this->setting('sandbox_orders_app_id'));
    }

    private function verifySandboxControlOrder(string $access, string $merchant): void
    {
        if (! $this->sandboxDirectOrders()) {
            return;
        }

        $id = (string) $this->setting('sandbox_control_order_id');
        $response = $this->orderRequest($access)->get(self::API.'/v1/orders/'.$id);
        $order = $response->json();
        abort_unless($response->successful() && is_array($order)
            && ($order['id'] ?? null) === $id
            && $this->id($order['user_id'] ?? null) === $merchant
            && $this->matchesDirectOrderApp($order)
            && ($order['type'] ?? null) === 'online'
            && ($order['currency'] ?? null) === 'PEN'
            && ($order['status'] ?? null) === 'processed'
            && ($order['status_detail'] ?? null) === 'accredited', 502, 'No se pudo verificar la orden de control de Mercado Pago Pruebas.');
    }

    public function customerCheckoutAvailable(Invoice $invoice, bool $forEmail): ?bool
    {
        if (! $this->configured() || ! $this->eligible($invoice, allowDraft: $forEmail)
            || ! filter_var(trim((string) $invoice->customer?->email), FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $this->checkoutConnection((int) $invoice->company_id) ? true : null;
    }

    private function checkoutConnection(int $companyId): ?object
    {
        $connection = $this->connection($companyId);
        if (! $connection || (bool) $connection->live !== $this->live()
            || (($this->sandboxOrdersOAuth() || $this->sandboxDirectOrders() || $this->sandboxPreferences())
                && $connection->merchant_id !== $this->id($this->setting('sandbox_seller_id')))) {
            return null;
        }

        return $connection;
    }

    public function createCheckout(Invoice $invoice): string
    {
        abort_unless($this->configured(), 503);
        $preferences = $this->sandboxPreferences();
        $email = trim((string) $invoice->customer()->value('email'));
        if ($preferences) {
            abort_unless(filter_var($email, FILTER_VALIDATE_EMAIL), 422, 'La factura necesita un correo válido del cliente.');
        }
        $checkout = DB::transaction(function () use ($invoice, $preferences): object {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            abort_unless($this->eligible($invoice), 422);
            $connection = $this->checkoutConnection((int) $invoice->company_id);
            abort_unless($connection, 409);
            if (! $this->live()) {
                $verified = DB::table(self::CHECKOUTS)->where('invoice_id', $invoice->id)
                    ->where('live', false)->where('status', 'test_verified')->exists();
                abort_if($verified, 409, 'Esta factura ya tiene un pago de prueba verificado.');
            }
            if ($preferences) {
                abort_if(DB::table(self::CHECKOUTS)->where('invoice_id', $invoice->id)->where('live', false)
                    ->where('status', 'pending')->whereNotNull('order_id')->exists(), 409, 'Esta factura ya tiene una orden pendiente.');
            }
            $existing = DB::table(self::CHECKOUTS)->where('invoice_id', $invoice->id)->where('status', 'pending')
                ->where('live', $this->live())->where('expires_at', '>', now())->first();
            if ($existing) {
                abort_unless((int) $existing->amount_minor === (int) $invoice->due_amount
                    && $existing->merchant_id === $connection->merchant_id
                    && str_starts_with($existing->reference, self::SANDBOX_PREFERENCE_PREFIX) === $preferences
                    && (! $preferences || $existing->checkout_url !== null), 409, 'Ya existe un cobro pendiente que debe revisarse.');
                return $existing;
            }
            abort_if(YapeDemoPayment::query()->where('invoice_id', $invoice->id)->whereNull('payment_id')
                ->where(fn ($query) => $query->where('expires_at', '>', now())->orWhereNotNull('code_digest'))
                ->exists(), 409, 'Ya existe un cobro Yape pendiente para esta factura.');
            $values = [
                'reference' => ($preferences ? self::SANDBOX_PREFERENCE_PREFIX : '').Str::uuid(), 'company_id' => $invoice->company_id, 'invoice_id' => $invoice->id,
                'merchant_id' => $connection->merchant_id, 'amount_minor' => (int) $invoice->due_amount,
                'live' => $this->live(), 'checkout_url' => null, 'status' => 'pending',
                'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
            ];
            DB::table(self::CHECKOUTS)->insert($values);
            return (object) $values;
        }, 3);
        if ($checkout->checkout_url) {
            abort_unless($this->isCheckoutUrl($checkout->checkout_url, $preferences), 502);

            return $checkout->checkout_url;
        }
        if ($preferences) {
            return $this->createSandboxPreference($checkout, $email);
        }
        abort_unless(filter_var($email, FILTER_VALIDATE_EMAIL), 422, 'La factura necesita un correo válido del cliente.');
        $amountMinor = (int) $checkout->amount_minor;
        $amount = sprintf('%d.%02d', intdiv($amountMinor, 100), $amountMinor % 100);
        $access = $this->orderAccess($checkout);
        $this->verifySandboxControlOrder($access, $checkout->merchant_id);
        $response = $this->orderRequest($access)
            ->withHeader('X-Idempotency-Key', $checkout->reference)->post(self::API.'/v1/orders', [
                'type' => 'online',
                'processing_mode' => 'manual',
                'expiration_time' => 'P1D',
                'external_reference' => $checkout->reference,
                'total_amount' => $amount,
                'payer' => ['email' => $email],
                'items' => [['title' => 'Factura de Saldar', 'quantity' => 1, 'unit_price' => $amount]],
            ]);
        $order = $response->json();
        $url = $order['checkout_url'] ?? null;
        $orderId = $order['id'] ?? null;
        abort_unless($response->successful() && is_array($order) && $this->matchesDirectOrderApp($order) && $this->isCheckoutUrl($url)
            && $this->validOrderId($orderId)
            && ($order['external_reference'] ?? null) === $checkout->reference
            && $this->id($order['user_id'] ?? null) === $checkout->merchant_id
            && ($order['currency'] ?? null) === 'PEN'
            && $this->minor($order['total_amount'] ?? null) === $amountMinor, 502);

        $query = DB::table(self::CHECKOUTS)->where('reference', $checkout->reference)->where('status', 'pending');
        $query->whereNull('order_id')->update(['checkout_url' => $url, 'order_id' => $orderId, 'updated_at' => now()]);
        abort_unless(DB::table(self::CHECKOUTS)->where('reference', $checkout->reference)
            ->where('order_id', $orderId)->where('status', 'pending')->exists(), 409);
        return $url;
    }

    private function createSandboxPreference(object $checkout, string $email): string
    {
        $access = $this->access((int) $checkout->company_id, $checkout->merchant_id);
        $response = $this->orderRequest($access)->post(self::API.'/checkout/preferences', [
            'external_reference' => $checkout->reference,
            'payer' => ['email' => $email],
            'items' => [[
                'title' => 'Factura de Saldar', 'quantity' => 1, 'currency_id' => 'PEN',
                'unit_price' => (int) $checkout->amount_minor / 100,
            ]],
            'expires' => true,
            'expiration_date_from' => Carbon::parse($checkout->created_at)->toIso8601String(),
            'expiration_date_to' => Carbon::parse($checkout->expires_at)->toIso8601String(),
        ]);
        $preference = $response->json();
        $url = $preference['init_point'] ?? null;
        $id = $preference['id'] ?? null;
        abort_unless($response->successful() && $this->isCheckoutUrl($url, true)
            && is_string($id) && preg_match('/\A[A-Za-z0-9-]{1,128}\z/', $id)
            && ($preference['external_reference'] ?? null) === $checkout->reference
            && $this->id($preference['collector_id'] ?? null) === $checkout->merchant_id, 502);

        $saved = DB::table(self::CHECKOUTS)->where('reference', $checkout->reference)->where('status', 'pending')
            ->whereNull('preference_id')->update(['checkout_url' => $url, 'preference_id' => $id, 'updated_at' => now()]);
        abort_unless($saved === 1, 409);

        return $url;
    }

    private function isCheckoutUrl(mixed $url, bool $preferences = false): bool
    {
        if (! is_string($url)) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && in_array($parts['host'] ?? '', ['www.mercadopago.com.pe', 'mercadopago.com.pe'], true)
            && ! isset($parts['user']) && ! isset($parts['port'])
            && preg_match($preferences ? '~\A/(?:mpe/)?checkout/(?:v1/)?(?:start|redirect|pay)\z~' : '~\A/(?:mpe/)?checkout/~', $parts['path'] ?? '') === 1;
    }

    public function signed(string $resource, string $requestId, string $signature, bool $order = false): bool
    {
        $secret = (string) $this->setting('webhook_secret');
        if ($secret === '' || ! ($order ? $this->validOrderId($resource) : $this->id($resource)) || ! preg_match('/\A[A-Za-z0-9._-]{1,128}\z/', $requestId)) {
            return false;
        }
        $parts = [];
        foreach (explode(',', $signature) as $pair) {
            $entry = explode('=', trim($pair), 2);
            if (count($entry) === 2) {
                $parts[$entry[0]] = $entry[1];
            }
        }
        if (! preg_match('/\A\d{10}(?:\d{3})?\z/', $parts['ts'] ?? '') || ! preg_match('/\A[0-9a-f]{64}\z/', $parts['v1'] ?? '')) {
            return false;
        }
        $suffix = ';request-id:'.$requestId.';ts:'.$parts['ts'].';';
        return hash_equals(hash_hmac('sha256', 'id:'.$resource.$suffix, $secret), $parts['v1'])
            || ($order && hash_equals(hash_hmac('sha256', 'id:'.strtolower($resource).$suffix, $secret), $parts['v1']));
    }

    public function reconcile(string $id, string $merchant): void
    {
        if (! $this->configured() || ! $this->id($merchant) || (! $this->live() && (
            ! $this->sandboxPreferences() || $merchant !== $this->id($this->setting('sandbox_seller_id'))
        ))) {
            return;
        }
        $connection = DB::table(self::CONNECTIONS)->where('merchant_id', $merchant)->where('live', $this->live())->first();
        if (! $connection) {
            return;
        }
        $response = Http::acceptJson()->withToken($this->access((int) $connection->company_id, $merchant))
            ->timeout(8)->withOptions(['allow_redirects' => false])->get(self::API.'/v1/payments/'.$id);
        if ($response->status() === 404) {
            return;
        }
        abort_unless($response->successful(), 503);
        $payload = $response->json();
        $reference = $payload['external_reference'] ?? null;
        $referencePattern = $this->live() ? '/\A[A-Za-z0-9]{48}\z/' : '/\A'.self::SANDBOX_PREFERENCE_PREFIX.'[0-9a-f-]{36}\z/';
        if (! is_string($reference) || ! preg_match($referencePattern, $reference)
            || $this->id($payload['id'] ?? null) !== $id
            || $this->id($payload['collector_id'] ?? null) !== $merchant || ($payload['live_mode'] ?? null) !== $this->live()) {
            return;
        }
        $this->recordCheckoutResult($connection, $reference, $id, $payload);
    }

    private function sandboxOrdersAccountingCompany(): ?string
    {
        return $this->live() || $this->sandboxPreferences()
            ? null
            : $this->id($this->setting('sandbox_orders_accounting_company_id'));
    }

    public function pollOrders(): int
    {
        if ($this->setting('poll_orders') !== true || ! $this->configured() || $this->sandboxPreferences()) {
            return 0;
        }

        $now = now();
        $accountingCompany = $this->sandboxOrdersAccountingCompany();
        $due = DB::table(self::CHECKOUTS)->where('live', $this->live())
            ->where(function ($query) use ($accountingCompany) {
                $query->where('status', 'pending');
                if ($accountingCompany !== null) {
                    $query->orWhere(fn ($verified) => $verified->where('company_id', $accountingCompany)
                        ->where('status', 'test_verified')->whereNull('payment_id'));
                }
            })->whereNotNull('order_id')
            ->where('expires_at', '>=', $now->copy()->subDay())
            ->where(fn ($query) => $query->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', $now));
        $orders = (clone $due)->orderBy('poll_attempts')->orderBy('reference')->limit(5)
            ->get(['reference', 'order_id', 'poll_attempts']);

        $queried = 0;
        foreach ($orders as $order) {
            $attempts = min((int) $order->poll_attempts + 1, 16);
            $delay = min(60, 2 ** min($attempts - 1, 6));
            $claimed = (clone $due)->where('reference', $order->reference)->where('poll_attempts', $order->poll_attempts)
                ->update(['poll_attempts' => $attempts, 'next_poll_at' => $now->copy()->addMinutes($delay)]);
            if ($claimed !== 1) {
                continue;
            }

            ++$queried;
            try {
                $this->reconcileOrder($order->order_id);
            } catch (\Exception $exception) {
                Log::warning('Mercado Pago order polling failed', [
                    'order_id' => $order->order_id,
                    'exception' => get_class($exception),
                ]);
            }
        }

        return $queried;
    }

    public function reconcileOrder(string $id): void
    {
        if (! $this->configured() || ! $this->validOrderId($id)) {
            return;
        }

        $checkout = DB::table(self::CHECKOUTS)->where('order_id', $id)->where('live', $this->live())->first();
        if (! $checkout) {
            return;
        }

        $connection = $this->connection((int) $checkout->company_id);
        if (! $connection || $connection->merchant_id !== $checkout->merchant_id
            || (bool) $connection->live !== $this->live()) {
            return;
        }

        $response = $this->orderRequest($this->orderAccess($checkout))->get(self::API.'/v1/orders/'.$id);
        abort_unless($response->successful(), 503);
        $order = $response->json();
        if (! is_array($order) || ! $this->matchesDirectOrderApp($order)
            || ($order['id'] ?? null) !== $id || ($order['external_reference'] ?? null) !== $checkout->reference
            || $this->id($order['user_id'] ?? null) !== $checkout->merchant_id
            || ($order['type'] ?? null) !== 'online') {
            return;
        }

        $status = $order['status'] ?? null;
        $detail = $order['status_detail'] ?? null;
        $reversed = in_array($status, ['refunded', 'charged_back'], true) || $detail === 'partially_refunded';
        $approved = $status === 'processed' && $detail === 'accredited';
        $paidAmount = $this->minor($order['total_paid_amount'] ?? null);
        $matchesAmount = $paidAmount === (int) $checkout->amount_minor
            && $this->minor($order['total_amount'] ?? null) === $paidAmount;
        $this->recordCheckoutResult($connection, $checkout->reference, $id, [
            'status' => $reversed ? 'refunded' : ($approved ? 'approved' : $status),
            'transaction_amount' => $matchesAmount ? $order['total_paid_amount'] : null,
            'currency_id' => $order['currency'] ?? null,
            'date_approved' => $order['last_updated_date'] ?? null,
            'gateway_metadata' => MercadoPagoOrderPaymentMetadata::fromVerifiedOrder($order),
        ], true);
    }

    private function recordCheckoutResult(object $connection, string $reference, string $id, array $payload, bool $order = false): void
    {
        DB::transaction(function () use ($connection, $reference, $id, $payload, $order): void {
            $query = DB::table(self::CHECKOUTS)->where('reference', $reference)->where('company_id', $connection->company_id)->where('merchant_id', $connection->merchant_id)->where('live', (bool) $connection->live);
            $query->where('order_id', $order ? $id : null);
            if (! $order && ! $connection->live) {
                $query->whereNotNull('preference_id');
            }
            $checkout = $query->lockForUpdate()->first();
            if (! $checkout) {
                return;
            }
            $status = $payload['status'] ?? null;
            if (in_array($checkout->status, ['paid', 'test_verified'], true) && (
                ($checkout->provider_payment_id === $id && (
                    in_array($status, ['refunded', 'charged_back'], true)
                    || (float) ($payload['transaction_amount_refunded'] ?? 0) > 0
                )) || ($checkout->provider_payment_id !== $id && $status === 'approved')
            )) {
                $query->update(['status' => 'review', 'updated_at' => now()]);
                return;
            }
            $sandboxAccounting = $order && ! $connection->live && $checkout->payment_id === null
                && (string) $checkout->company_id === $this->sandboxOrdersAccountingCompany()
                && $this->validOrderId($id);
            $previouslyVerified = $sandboxAccounting && $checkout->status === 'test_verified'
                && $checkout->provider_payment_id === $id;
            if (($checkout->status !== 'pending' && ! $previouslyVerified) || $status !== 'approved') {
                return;
            }
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($checkout->invoice_id);
            if ((int) $invoice->company_id !== (int) $checkout->company_id || ! $this->eligible($invoice)
                || (int) $invoice->due_amount !== (int) $checkout->amount_minor
                || ($payload['currency_id'] ?? null) !== 'PEN'
                || $this->minor($payload['transaction_amount'] ?? null) !== (int) $checkout->amount_minor
                || (float) ($payload['transaction_amount_refunded'] ?? 0) > 0) {
                $query->update(['status' => 'review', 'updated_at' => now()]);
                return;
            }
            try {
                $approvedAt = Carbon::parse($payload['date_approved'] ?? now());
            } catch (\Exception) {
                $query->update(['status' => 'review', 'updated_at' => now()]);
                return;
            }
            Company::query()->lockForUpdate()->findOrFail($invoice->company_id);
            if (! DB::table(self::CONNECTIONS)->where('company_id', $invoice->company_id)->where('merchant_id', $checkout->merchant_id)->where('live', (bool) $connection->live)->exists()) {
                return;
            }
            if (! $connection->live && ! $sandboxAccounting) {
                $query->update(['provider_payment_id' => $id, 'status' => 'test_verified', 'updated_at' => now()]);
                return;
            }
            $method = PaymentMethod::query()->firstOrCreate(['company_id' => $invoice->company_id, 'name' => $sandboxAccounting ? 'Mercado Pago (prueba)' : 'Mercado Pago', 'type' => PaymentMethod::TYPE_GENERAL]);
            $numbering = app(PaymentNumberAssigner::class)->next(new Payment, (int) $invoice->company_id, (int) $invoice->customer_id, generateNumber: true);
            $metadata = $payload['gateway_metadata'] ?? [];
            if ($metadata !== []) {
                $paymentModel = new Payment;
                if (! $paymentModel->getConnection()->getSchemaBuilder()->hasColumns($paymentModel->getTable(), array_keys($metadata))) {
                    $metadata = [];
                }
            }
            $payment = app(PaymentService::class)->create([
                'company_id' => $invoice->company_id, 'customer_id' => $invoice->customer_id, 'currency_id' => $invoice->currency_id,
                'payment_date' => $approvedAt->toDateString(), 'payment_number' => $numbering->number,
                'payment_method_id' => $method->id, 'amount' => $checkout->amount_minor, 'notes' => 'Mercado Pago: '.$id,
            ] + $metadata, [['invoice_id' => $invoice->id, 'amount' => $checkout->amount_minor]]);
            $query->update(['provider_payment_id' => $id, 'payment_id' => $payment->id, 'status' => 'paid', 'updated_at' => now()]);
        }, 3);
    }

    private function eligible(Invoice $invoice, bool $allowDraft = false): bool
    {
        return (in_array($invoice->status, [Invoice::STATUS_SENT, Invoice::STATUS_VIEWED], true)
            || ($allowDraft && $invoice->status === Invoice::STATUS_DRAFT))
            && ! $invoice->isCreditNote() && $invoice->due_amount > 0 && $invoice->currency?->code === 'PEN'
            && (int) CompanySetting::getSetting('currency', $invoice->company_id) === (int) $invoice->currency_id;
    }

    private function minor(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        if (! preg_match('/\A(\d{1,10})(?:\.(\d{1,2}))?\z/', (string) $value, $parts)) {
            return null;
        }
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private function validOrderId(mixed $id): bool
    {
        $prefix = $this->live() ? 'ORD' : 'ORDTST';
        return is_string($id) && preg_match('/\A'.$prefix.'[0-9A-Z]{26}\z/', $id) === 1;
    }

    private function id(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/\A[1-9]\d{0,30}\z/', (string) $value) ? (string) $value : null;
    }
}
