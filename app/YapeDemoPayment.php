<?php

namespace Modules\PaymentGatewayManager;

use App\Domains\Sales\Models\Invoice;
use Illuminate\Database\Eloquent\Model;

final class YapeDemoPayment extends Model
{
    protected $table = 'pgm_yape_demo_payments';

    protected $primaryKey = 'token';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['token', 'invoice_id', 'amount_minor', 'expires_at', 'code_digest', 'notice_id', 'payment_id', 'explicit_demo', 'status', 'review_reason'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'amount_minor' => 'integer', 'explicit_demo' => 'boolean'];
    }

    public static function eligible(Invoice $invoice, bool $explicitDemo = false): bool
    {
        return ! $invoice->isCreditNote()
            && in_array($invoice->status, [Invoice::STATUS_SENT, Invoice::STATUS_VIEWED], true)
            && $invoice->customer !== null
            && ($explicitDemo || str_starts_with((string) $invoice->customer->name, 'DEMO ·'))
            && $invoice->currency?->code === 'PEN'
            && $invoice->due_amount > 0;
    }
}
