<?php

namespace Modules\PaymentGatewayManager;

use Illuminate\Database\Eloquent\Model;

final class YapePaymentNotice extends Model
{
    protected $table = 'pgm_yape_payment_notices';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'amount_minor',
        'occurred_at',
        'code_digest',
        'status',
        'matched_checkout_token',
        'payment_id',
        'review_reason',
    ];

    protected function casts(): array
    {
        return ['company_id' => 'integer', 'amount_minor' => 'integer', 'occurred_at' => 'datetime'];
    }
}
