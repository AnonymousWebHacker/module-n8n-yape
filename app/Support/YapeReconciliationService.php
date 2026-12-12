<?php

namespace Modules\PaymentGatewayManager\Support;

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Receivables\Application\PaymentService;
use App\Domains\Receivables\Contracts\PaymentNumberAssigner;
use App\Domains\Receivables\Models\Payment;
use App\Domains\Receivables\Models\PaymentMethod;
use App\Domains\Sales\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\PaymentGatewayManager\YapeDemoPayment;
use Modules\PaymentGatewayManager\YapePaymentNotice;

final class YapeReconciliationService
{
    public function receiveNotice(array $data, int $companyId): array
    {
        return DB::transaction(function () use ($data, $companyId): array {
            $eventId = strtolower($data['event_id']);
            $occurredAt = CarbonImmutable::parse($data['occurred_at'])
                ->setMicrosecond(0)
                ->setTimezone((string) config('app.timezone', 'UTC'));
            $codeDigest = $this->digest($eventId, $data['payment_code']);
            $notice = YapePaymentNotice::query()->lockForUpdate()->find($eventId);

            if ($notice) {
                abort_unless(
                    $notice->company_id === $companyId
                        && $notice->amount_minor === (int) $data['amount_minor']
                        && $notice->occurred_at?->equalTo($occurredAt)
                        && hash_equals($notice->code_digest, $codeDigest),
                    409,
                );
            } else {
                $notice = YapePaymentNotice::query()->create([
                    'id' => $eventId,
                    'company_id' => $companyId,
                    'amount_minor' => (int) $data['amount_minor'],
                    'occurred_at' => $occurredAt,
                    'code_digest' => $codeDigest,
                    'status' => 'pending',
                ]);
            }

            if ($notice->status === 'matched' || $notice->status === 'review') {
                return ['status' => $notice->status === 'matched' ? 'accepted' : 'review'];
            }

            $checkouts = $this->matchingCheckouts($notice, $data['payment_code']);
            if ($checkouts->count() > 1) {
                $notice->update(['status' => 'review', 'review_reason' => 'ambiguous_checkout']);
                foreach ($checkouts as $checkout) {
                    $checkout->update(['status' => 'review', 'review_reason' => 'ambiguous_checkout']);
                }

                return ['status' => 'review'];
            }
            if ($checkouts->isEmpty()) {
                return ['status' => 'accepted'];
            }

            $checkout = $checkouts->first();
            $sameCheckoutNotices = $this->matchingNotices($checkout, $data['payment_code']);
            if ($sameCheckoutNotices->count() !== 1) {
                $notice->update(['status' => 'review', 'review_reason' => 'ambiguous_notice']);
                $checkout->update(['status' => 'review', 'review_reason' => 'ambiguous_notice']);

                return ['status' => 'review'];
            }

            if (! $this->recordPayment($checkout, $notice)) {
                return ['status' => 'review'];
            }

            return ['status' => 'accepted', 'payment_id' => $checkout->payment_id];
        }, 3);
    }

    public function submitCode(YapeDemoPayment $checkout, string $code): array
    {
        return DB::transaction(function () use ($checkout, $code): array {
            $checkout = YapeDemoPayment::query()->lockForUpdate()->findOrFail($checkout->token);

            if ($checkout->payment_id) {
                return ['status' => 'paid', 'payment_id' => $checkout->payment_id];
            }
            $invoice = Invoice::query()->findOrFail($checkout->invoice_id);
            abort_if($checkout->expires_at->isPast() || ! $checkout->destinationMatches((int) $invoice->company_id), 410);

            $checkout->update([
                'code_digest' => $this->digest($checkout->token, $code),
                'status' => 'waiting_for_notice',
                'review_reason' => null,
            ]);

            $notices = $this->matchingNotices($checkout, $code);
            if ($notices->isEmpty()) {
                return ['status' => 'waiting_for_notice'];
            }
            if ($notices->count() !== 1) {
                $checkout->update(['status' => 'review', 'review_reason' => 'ambiguous_notice']);
                foreach ($notices as $notice) {
                    $notice->update(['status' => 'review', 'review_reason' => 'ambiguous_notice']);
                }

                return ['status' => 'review'];
            }

            $notice = $notices->first();
            $checkouts = $this->matchingCheckouts($notice, $code);
            if ($checkouts->count() !== 1 || $checkouts->first()->token !== $checkout->token) {
                $checkout->update(['status' => 'review', 'review_reason' => 'ambiguous_checkout']);
                $notice->update(['status' => 'review', 'review_reason' => 'ambiguous_checkout']);

                return ['status' => 'review'];
            }

            if (! $this->recordPayment($checkout, $notice)) {
                return ['status' => 'review'];
            }

            return ['status' => 'paid', 'payment_id' => $checkout->payment_id];
        }, 3);
    }

    public function checkoutStatus(YapeDemoPayment $checkout): string
    {
        if ($checkout->payment_id) {
            return 'paid';
        }

        if ($checkout->status === 'review') {
            return 'review';
        }

        $invoice = Invoice::query()->find($checkout->invoice_id);
        if (! $invoice) {
            return 'review';
        }
        if ((int) $invoice->due_amount <= 0) {
            return 'paid';
        }
        if (! $checkout->destinationMatches((int) $invoice->company_id)
            || (int) $invoice->due_amount !== $checkout->amount_minor) {
            return 'review';
        }
        if ($checkout->expires_at->isPast() && ! $checkout->code_digest) {
            return 'expired';
        }

        return $checkout->code_digest ? 'waiting_for_notice' : 'waiting_for_code';
    }

    private function matchingCheckouts(YapePaymentNotice $notice, string $code)
    {
        $eventTime = $notice->occurred_at;
        return YapeDemoPayment::query()
            ->whereIn('invoice_id', Invoice::query()->select('id')->where('company_id', $notice->company_id))
            ->where('amount_minor', $notice->amount_minor)
            ->whereNotNull('code_digest')
            ->whereNull('payment_id')
            ->whereNull('notice_id')
            ->where('status', '!=', 'review')
            ->where('created_at', '<=', $eventTime)
            ->where('expires_at', '>=', $eventTime)
            ->lockForUpdate()
            ->get()
            ->filter(fn (YapeDemoPayment $checkout): bool => hash_equals(
                $checkout->code_digest,
                $this->digest($checkout->token, $code),
            ))
            ->values();
    }

    private function matchingNotices(YapeDemoPayment $checkout, string $code)
    {
        $from = $checkout->created_at;
        $to = $checkout->expires_at;

        return YapePaymentNotice::query()
            ->where('company_id', Invoice::query()->select('company_id')->whereKey($checkout->invoice_id))
            ->where('amount_minor', $checkout->amount_minor)
            ->where('status', 'pending')
            ->whereBetween('occurred_at', [$from, $to])
            ->lockForUpdate()
            ->get()
            ->filter(fn (YapePaymentNotice $notice): bool => hash_equals(
                $notice->code_digest,
                $this->digest($notice->id, $code),
            ))
            ->values();
    }

    private function recordPayment(YapeDemoPayment $checkout, YapePaymentNotice $notice): bool
    {
        abort_if($checkout->payment_id || $notice->payment_id, 409);

        $invoice = Invoice::query()->lockForUpdate()->findOrFail($checkout->invoice_id);
        if (! $checkout->destinationMatches((int) $invoice->company_id)
            || (int) $invoice->company_id !== $notice->company_id
            || ! YapeDemoPayment::eligible($invoice, $checkout->explicit_demo)
            || (int) $invoice->due_amount !== $checkout->amount_minor
            || (int) CompanySetting::getSetting('currency', $invoice->company_id) !== (int) $invoice->currency_id) {
            $checkout->update(['status' => 'review', 'review_reason' => 'invoice_changed']);
            $notice->update(['status' => 'review', 'review_reason' => 'invoice_changed']);

            return false;
        }

        Company::query()->lockForUpdate()->findOrFail($invoice->company_id);
        $method = PaymentMethod::query()->firstOrCreate([
            'company_id' => $invoice->company_id,
            'name' => 'Yape',
            'type' => PaymentMethod::TYPE_GENERAL,
        ]);
        $numbering = app(PaymentNumberAssigner::class)->next(
            new Payment,
            (int) $invoice->company_id,
            (int) $invoice->customer_id,
            generateNumber: true,
        );

        $payment = app(PaymentService::class)->create([
            'company_id' => $invoice->company_id,
            'customer_id' => $invoice->customer_id,
            'currency_id' => $invoice->currency_id,
            'payment_date' => $notice->occurred_at->toDateString(),
            'payment_number' => $numbering->number,
            'payment_method_id' => $method->id,
            'amount' => $checkout->amount_minor,
            'notes' => 'Pago Yape conciliado. Aviso: '.$notice->id,
        ], [['invoice_id' => $invoice->id, 'amount' => $checkout->amount_minor]]);

        $checkout->update([
            'notice_id' => $notice->id,
            'payment_id' => $payment->id,
            'status' => 'paid',
            'review_reason' => null,
        ]);
        $notice->update([
            'status' => 'matched',
            'matched_checkout_token' => $checkout->token,
            'payment_id' => $payment->id,
            'review_reason' => null,
        ]);

        return true;
    }

    private function digest(string $key, string $code): string
    {
        return hash_hmac('sha256', $key.':'.$code, (string) config('app.key'));
    }
}
