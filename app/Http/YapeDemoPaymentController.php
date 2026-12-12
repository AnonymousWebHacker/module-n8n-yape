<?php

namespace Modules\PaymentGatewayManager\Http;

use App\Domains\Receivables\Models\Payment;
use App\Domains\Sales\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Modules\PaymentGatewayManager\YapeDemoPayment;
use Modules\PaymentGatewayManager\Support\YapeReconciliationService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class YapeDemoPaymentController
{
    public function logo(): BinaryFileResponse
    {
        return response()->file(module_path('PaymentGatewayManager', 'resources/images/yape-logo.png'), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function show(string $token): Response
    {
        $checkout = $this->checkout($token);
        $invoice = Invoice::query()->findOrFail($checkout->invoice_id);

        $settled = (int) $invoice->due_amount <= 0;
        abort_if(
            ! $checkout->payment_id && ! $settled
                && (($checkout->expires_at->isPast() && ! $checkout->code_digest)
                    || (int) $invoice->due_amount !== $checkout->amount_minor),
            410,
            'Usa el enlace del correo más reciente de la factura.',
        );

        $qr = YapeDemoPayment::companyQr((int) $invoice->company_id);
        // Verify the exact QR we send, not a second read of mutable settings.
        abort_if(! $settled && ! $checkout->payment_id && $checkout->qr_binding !== null
            && (! YapeDemoPayment::companyReceiverActive((int) $invoice->company_id)
                || $qr === null || ! hash_equals($checkout->qr_binding, hash('sha256', $qr))),
            410, 'Este enlace ya no está activo. Pide un nuevo enlace al negocio.');
        abort_unless($qr !== null || $settled || $checkout->payment_id, 503, 'La empresa todavía no configuró su QR de Yape.');

        return response()->view('pgm::yape-demo', [
            'checkout' => $checkout,
            'settled' => $settled,
            'invoiceNumber' => $invoice->invoice_number,
            'receiptUrl' => $this->receiptUrl($checkout),
            'companyName' => $invoice->company->name,
            'companyLogo' => $invoice->company->logo,
            'amount' => sprintf('%d.%02d', intdiv($checkout->amount_minor, 100), $checkout->amount_minor % 100),
            'qr' => $qr,
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function status(string $token, YapeReconciliationService $reconciliation): JsonResponse
    {
        $checkout = $this->checkout($token);
        $status = $reconciliation->checkoutStatus($checkout);

        return response()->json([
            'status' => $status,
            'payment_id' => $checkout->payment_id,
            'receipt_url' => $status === 'paid' ? $this->receiptUrl($checkout) : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function confirm(YapeDemoCodeRequest $request, string $token, YapeReconciliationService $reconciliation): JsonResponse
    {
        $checkout = $this->checkout($token);
        $result = $reconciliation->submitCode($checkout, $request->validated('code'));
        $status = $result['status'] === 'paid' ? 'confirmed' : $result['status'];

        return response()->json([
            'status' => $status,
            'payment_id' => $status === 'confirmed' ? $this->checkout($token)->payment_id : null,
            'receipt_url' => $status === 'confirmed' ? $this->receiptUrl($this->checkout($token)) : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function receipt(string $token): Response
    {
        $checkout = $this->checkout($token);
        $payment = Payment::query()->findOrFail($checkout->payment_id);

        return $payment->getGeneratedPDFOrStream('payment')
            ->header('Content-Disposition', 'attachment; filename="recibo-de-pago.pdf"')
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function receiptUrl(YapeDemoPayment $checkout): ?string
    {
        return $checkout->payment_id
            ? URL::temporarySignedRoute('pgm.yape.checkout.receipt', now()->addMinutes(15), ['token' => $checkout->token])
            : null;
    }

    private function checkout(string $token, bool $lock = false): YapeDemoPayment
    {
        return YapeDemoPayment::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($token);
    }
}
