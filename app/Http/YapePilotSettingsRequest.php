<?php

namespace Modules\PaymentGatewayManager\Http;

use Illuminate\Foundation\Http\FormRequest;

final class YapePilotSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'receiver_company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'enabled' => ['required', 'boolean'],
            'n8n_webhook_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url:https'],
            'token' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._~-]{32,128}$/D'],
        ];
    }
}
