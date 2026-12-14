<?php

namespace Modules\PaymentGatewayManager\Http;

use App\Domains\Accounts\Models\Company;
use App\Domains\Sales\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\PaymentGatewayManager\Support\MercadoPagoService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class MercadoPagoController
{
    public function __construct(private readonly MercadoPagoService $provider) {}

    public function logo(): BinaryFileResponse
    {
        return response()->file(module_path('PaymentGatewayManager', 'resources/images/mercado-pago.png'), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $connection = $this->provider->connection((int) $company->id);
        $live = $this->provider->live();
        $connected = $this->provider->configured() && $connection && (bool) $connection->live === $live;
        return response()->json([
            'configured' => $this->provider->configured(), 'connected' => (bool) $connected,
            'merchant_id' => $connected ? $connection->merchant_id : null,
            'environment' => $live ? 'production' : 'test',
        ])->header('Cache-Control', 'no-store');
    }

    public function connect(Request $request): JsonResponse
    {
        $company = $this->company($request);
        return response()->json([
            'authorization_url' => $this->provider->oauthUrl((int) $company->id, (int) $request->user()->id),
        ])->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = $request->query('state');
        abort_unless(is_string($state), 403);
        $user = (int) $request->user()->id;
        $attempt = $this->provider->consumeState($state, $user);
        abort_unless(Company::query()->whereKey($attempt->company_id)->where('owner_id', $user)->exists(), 403);
        $code = $request->query('code');
        $hasCode = is_string($code) && trim($code) !== '';
        $error = $request->query('error');
        if (! $hasCode || $error !== null) {
            $this->provider->logIncompleteCallback((int) $attempt->company_id, $hasCode, $error);

            return $this->returnToSettings('cancelled');
        }
        try {
            $this->provider->connect($attempt, $code, $user);
        } catch (HttpExceptionInterface $exception) {
            return $this->returnToSettings($exception->getStatusCode() === 409 ? 'already_connected' : 'error');
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return $this->returnToSettings('error');
        }
        return $this->returnToSettings('connected');
    }

    private function returnToSettings(string $status): RedirectResponse
    {
        return redirect('/admin/settings/payment-gateway-manager?mercado_pago='.$status)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function disconnect(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $this->provider->disconnect((int) $company->id, (int) $request->user()->id);
        return response()->json(['connected' => false]);
    }

    public function checkout(Request $request, string $invoice): JsonResponse
    {
        $company = $this->company($request);
        $record = Invoice::query()->where('company_id', $company->id)->findOrFail($invoice);
        return response()->json(['checkout_url' => $this->provider->createCheckout($record)])->header('Cache-Control', 'no-store');
    }

    public function webhook(Request $request): JsonResponse
    {
        $type = $request->input('type');
        if (! in_array($type, ['payment', 'order'], true)) {
            return response()->json(['status' => 'ignored']);
        }

        $resource = $request->query('data_id') ?? $request->query('data.id');
        $order = $type === 'order';
        abort_unless(is_string($resource) && $this->provider->signed(
            $resource, (string) $request->header('x-request-id'), (string) $request->header('x-signature'), $order,
        ), 401);

        if ($order) {
            $this->provider->reconcileOrder($resource);
        } else {
            $merchant = $request->input('user_id');
            if (is_int($merchant) || is_string($merchant)) {
                $this->provider->reconcile($resource, (string) $merchant);
            }
        }
        return response()->json(['status' => 'received']);
    }

    private function company(Request $request): Company
    {
        $id = $request->header('company');
        abort_unless(is_string($id) && ctype_digit($id) && (int) $id > 0, 403);
        $user = $request->user();
        $company = $user->companies()->whereKey((int) $id)->where('owner_id', $user->id)->first();
        abort_unless($company, 403);
        return $company;
    }
}
