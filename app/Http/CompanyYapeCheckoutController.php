<?php

namespace Modules\PaymentGatewayManager\Http;

use App\Domains\Accounts\Models\Company;
use App\Domains\Sales\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\PaymentGatewayManager\YapeDemoPayment;

final class CompanyYapeCheckoutController
{
    public function create(Request $request, int $invoice): JsonResponse
    {
        $company = Company::query()->findOrFail($request->header('company'));
        Gate::authorize('manage company', $company);
        $link = DB::transaction(function () use ($company, $invoice): string {
            $current = Invoice::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($invoice);
            abort_unless(YapeDemoPayment::eligible($current, true), 422, 'Factura no disponible para cobro por Yape.');
            abort_unless(YapeDemoPayment::companyReceiverActive((int) $company->id), 409, 'Activa el receptor de esta empresa.');
            $qr = YapeDemoPayment::companyQr((int) $company->id);
            abort_if($qr === null, 409, 'Configura el QR de Yape de la empresa.');
            abort_if(DB::table('pgm_mp_checkouts')->where('invoice_id', $current->id)->where('live', true)
                ->where('status', 'pending')->where('expires_at', '>', now())->exists(), 409, 'Ya existe un checkout de Mercado Pago en curso.');
            $binding = hash('sha256', $qr);
            $checkout = YapeDemoPayment::query()->where('invoice_id', $current->id)->lockForUpdate()->first();
            if ($checkout) {
                // Do not change an issued destination after a code was submitted.
                abort_if($checkout->payment_id || $checkout->notice_id || $checkout->code_digest
                    || $checkout->status === 'review' || (! $checkout->qr_binding && ! $checkout->expires_at->isPast()),
                    409, 'Hay un checkout anterior que debe revisarse primero.');
                if (! $checkout->expires_at->isPast() && $checkout->amount_minor === (int) $current->due_amount
                    && $checkout->qr_binding && hash_equals($binding, $checkout->qr_binding)) {
                    return route('pgm.yape.checkout.show', ['token' => $checkout->token]);
                }
                // There is one checkout row per invoice; rotating its token invalidates the old link.
                $checkout->forceFill([
                    'token' => Str::random(48), 'amount_minor' => $current->due_amount,
                    'expires_at' => now()->addDay(), 'created_at' => now(), 'explicit_demo' => true,
                    'qr_binding' => $binding, 'status' => 'waiting_for_code', 'review_reason' => null,
                ])->save();
            } else {
                $checkout = YapeDemoPayment::query()->create([
                    'invoice_id' => $current->id, 'token' => Str::random(48), 'amount_minor' => $current->due_amount,
                    'expires_at' => now()->addDay(), 'explicit_demo' => true, 'qr_binding' => $binding,
                ]);
            }

            return route('pgm.yape.checkout.show', ['token' => $checkout->token]);
        }, 3);

        return response()->json(['checkout_url' => $link])->header('Cache-Control', 'no-store');
    }
}
