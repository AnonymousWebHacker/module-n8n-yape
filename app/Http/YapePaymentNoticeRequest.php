<?php

namespace Modules\PaymentGatewayManager\Http;

use Illuminate\Foundation\Http\FormRequest;
use Modules\PaymentGatewayManager\YapePilotSettings;

final class YapePaymentNoticeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $settings = YapePilotSettings::query()->find(YapePilotSettings::ID);
        abort_unless($settings?->enabled && filled($settings->token_hash), 404);
        abort_unless(hash_equals($settings->token_hash, hash('sha256', $this->bearerToken() ?? '')), 401);

        abort_unless($settings->receiver_company_id, 503);
        $this->attributes->set('receiver_company_id', (int) $settings->receiver_company_id);

        return true;
    }

    public function rules(): array
    {
        return [
            'event_id' => ['required', 'uuid'],
            'occurred_at' => ['required', 'date'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'currency' => ['required', 'in:PEN'],
            'payment_code' => ['required', 'string', 'regex:/^[0-9]{3}$/D'],
        ];
    }
}
