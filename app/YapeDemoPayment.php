<?php

namespace Modules\PaymentGatewayManager;

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Sales\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class YapeDemoPayment extends Model
{
    protected $table = 'pgm_yape_demo_payments';

    protected $primaryKey = 'token';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['token', 'invoice_id', 'amount_minor', 'expires_at', 'code_digest', 'notice_id', 'payment_id', 'explicit_demo', 'status', 'review_reason', 'qr_binding'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'amount_minor' => 'integer', 'explicit_demo' => 'boolean'];
    }


    public static function companyQr(int $companyId): ?string
    {
        $qr = CompanySetting::getSetting('module.payment-gateway-manager.yape_qr', $companyId);

        return is_string($qr) && preg_match('~\Adata:image/(?:png|jpeg);base64,[A-Za-z0-9+/]+={0,2}\z~', $qr) === 1
            ? $qr
            : null;
    }

    public static function companyReceiverActive(int $companyId): bool
    {
        return DB::table('pgm_wallet_receivers')->where('company_id', $companyId)
            ->where('enabled', true)->whereNotNull('token_hash')->exists();
    }

    public function destinationMatches(int $companyId): bool
    {
        if ($this->qr_binding === null) {
            return true; // Existing pilot checkout; keep its historical behavior.
        }
        $qr = self::companyQr($companyId);

        return self::companyReceiverActive($companyId) && $qr !== null && hash_equals($this->qr_binding, hash('sha256', $qr));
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
