<?php

namespace Modules\PaymentGatewayManager;

use App\Domains\Sales\Models\Invoice;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class YapeDemoLink extends Command
{
    protected $signature = 'yape:demo-link {invoice : Internal invoice ID} {--simulate : Explicitly authorize this invoice for simulated payment}';

    protected $description = 'Create a private checkout link for a sent PEN test invoice';

    public function handle(): int
    {
        $invoice = Invoice::query()->findOrFail($this->argument('invoice'));
        $existing = YapeDemoPayment::query()->where('invoice_id', $invoice->id)->first();
        $explicitDemo = (bool) $this->option('simulate');
        if ($existing?->payment_id || ! YapeDemoPayment::eligible($invoice, $explicitDemo || (bool) $existing?->explicit_demo)) {
            $this->error('Use an unpaid, sent PEN invoice. For an existing customer without the DEMO prefix, pass --simulate for a dedicated test invoice.');

            return self::FAILURE;
        }

        $checkout = YapeDemoPayment::query()->firstOrCreate(['invoice_id' => $invoice->id], [
            'token' => Str::random(48),
            'amount_minor' => $invoice->due_amount,
            'expires_at' => now()->addDay(),
        ]);
        if ($checkout->expires_at->isPast() || $checkout->amount_minor !== (int) $invoice->due_amount) {
            $this->error('This checkout expired or its balance changed. Use a new demo invoice.');

            return self::FAILURE;
        }

        if ($explicitDemo && ! $checkout->explicit_demo) {
            $checkout->update(['explicit_demo' => true]);
        }

        $this->line(route('pgm.yape.checkout.show', ['token' => $checkout->token]));

        return self::SUCCESS;
    }
}
