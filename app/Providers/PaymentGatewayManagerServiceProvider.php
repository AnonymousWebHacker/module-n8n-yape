<?php

namespace Modules\PaymentGatewayManager\Providers;

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Sales\Models\Invoice;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvoiceShelf\Modules\Registry;
use InvoiceShelf\Modules\Support\ModuleServiceProvider;
use Modules\PaymentGatewayManager\PollMercadoPagoOrders;
use Modules\PaymentGatewayManager\Support\MercadoPagoService;
use Modules\PaymentGatewayManager\YapeDemoLink;
use Modules\PaymentGatewayManager\YapeDemoPayment;
use Modules\PaymentGatewayManager\YapePilotSettings;

final class PaymentGatewayManagerServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'PaymentGatewayManager';

    protected string $nameLower = 'paymentgatewaymanager';

    public function register(): void
    {
        parent::register();
        $this->mergeConfigFrom(module_path($this->name, 'config/mercado-pago.php'), 'pgm-mercado-pago');
    }

    public function boot(): void
    {
        parent::boot();
        $this->loadViewsFrom(module_path($this->name, 'resources/views'), 'pgm');
        $this->commands([YapeDemoLink::class, PollMercadoPagoOrders::class]);
        if (config('pgm-mercado-pago.poll_orders') === true) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('pgm:mercado-pago-poll-orders')->everyMinute()->withoutOverlapping(5);
            });
        }

        $this->loadRoutesFrom(module_path($this->name, 'routes/yape.php'));
        $this->loadRoutesFrom(module_path($this->name, 'routes/wallet-checkout.php'));
        $this->loadRoutesFrom(module_path($this->name, 'routes/mercado-pago.php'));
        Event::listen('invoiceshelf.invoice.customer-checkout-available', MercadoPagoService::class.'@customerCheckoutAvailable');
        Event::listen('invoiceshelf.invoice.start-customer-checkout', MercadoPagoService::class.'@createCheckout');
        Event::listen('invoiceshelf.invoice.preparing-payment-email', $this->preparePaymentEmail(...));
        Event::listen('invoiceshelf.invoice.previewing-payment-email', fn (Invoice $invoice, array $envelope): ?string => $this->preparePaymentEmail($invoice, $envelope, preview: true));
        Registry::registerScript('payment-gateway-manager', module_path($this->name, 'dist/init.js'));
    }

    private function preparePaymentEmail(Invoice $invoice, array $envelope, bool $preview = false): ?string
    {
        $recipient = trim((string) $invoice->customer?->email);
        $testRecipient = trim((string) config('invoiceshelf.yape_email_pilot.test_recipient'));
        $destination = is_string($envelope['to'] ?? null) ? trim($envelope['to']) : '';

        if ((int) config('invoiceshelf.yape_email_pilot.company_id') !== (int) $invoice->company_id
            || ! filter_var($destination, FILTER_VALIDATE_EMAIL)
            || (strcasecmp($recipient, $destination) !== 0 && strcasecmp($testRecipient, $destination) !== 0)
            || filled($envelope['cc'] ?? null) || filled($envelope['bcc'] ?? null)
            || ! YapePilotSettings::query()->find(YapePilotSettings::ID)?->enabled
            || $invoice->currency?->code !== 'PEN'
            || (int) CompanySetting::getSetting('currency', $invoice->company_id) !== (int) $invoice->currency_id) {
            return null;
        }

        $prepareCheckout = function () use ($invoice, $preview): ?string {
            $current = $preview ? $invoice : Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if (! in_array($current->status, [Invoice::STATUS_DRAFT, Invoice::STATUS_SENT, Invoice::STATUS_VIEWED], true)
                || $current->isCreditNote() || $current->due_amount <= 0
                || $current->customer_id !== $invoice->customer_id
                || $current->currency_id !== $invoice->currency_id) {
                return null;
            }

            $checkout = YapeDemoPayment::query()->where('invoice_id', $current->id)->first();
            $link = $checkout ? route('pgm.yape.checkout.show', ['token' => $checkout->token]) : null;
            $legacyLink = $checkout ? route('pgm.yape.demo.show', ['token' => $checkout->token]) : null;
            if (filled($current->payment_link) && ! in_array($current->payment_link, [$link, $legacyLink], true)) {
                return null;
            }

            if ($checkout?->payment_id || $checkout?->qr_binding !== null) {
                return null;
            }

            if ($preview) {
                return '#';
            }

            $checkout ??= YapeDemoPayment::query()->firstOrCreate(['invoice_id' => $current->id], [
                'token' => Str::random(48),
                'amount_minor' => $current->due_amount,
                'expires_at' => now()->addDay(),
                'explicit_demo' => true,
            ]);

            if ($checkout->amount_minor !== (int) $current->due_amount) {
                $checkout->fill([
                    'token' => Str::random(48),
                    'amount_minor' => (int) $current->due_amount,
                    'expires_at' => now()->addDay(),
                    'code_digest' => null,
                ]);
            } elseif ($checkout->expires_at->isPast()) {
                $checkout->fill(['expires_at' => now()->addDay(), 'code_digest' => null]);
            }
            $checkout->fill(['explicit_demo' => true])->save();

            $link = route('pgm.yape.checkout.show', ['token' => $checkout->token]);
            $current->forceFill(['payment_link' => $link])->save();

            return $link;
        };

        $paymentLink = $preview ? $prepareCheckout() : DB::transaction($prepareCheckout, 3);

        if ($paymentLink === null) {
            return null;
        }

        if (! $preview) {
            $invoice->payment_link = $paymentLink;
        }

        return 'Pagar con Yape';
    }
}
