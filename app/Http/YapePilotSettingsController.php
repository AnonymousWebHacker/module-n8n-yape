<?php

namespace Modules\PaymentGatewayManager\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Modules\PaymentGatewayManager\YapePilotSettings;

final class YapePilotSettingsController
{
    public function show(): JsonResponse
    {
        $settings = YapePilotSettings::query()->find(YapePilotSettings::ID);

        return response()->json([
            'receiver_company_id' => $settings?->receiver_company_id,
            'enabled' => $settings?->enabled ?? false,
            'has_token' => $settings?->token_hash !== null,
            'n8n_webhook_url' => $settings?->n8n_webhook_url,
            'webhook_url' => route('pgm.yape.notifications'),
        ]);
    }

    public function update(YapePilotSettingsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $token = $data['token'] ?? null;
        $enabled = $request->boolean('enabled');
        $query = YapePilotSettings::query();

        if ($enabled && $token === null && ! $query->whereKey(YapePilotSettings::ID)->whereNotNull('token_hash')->exists()) {
            throw ValidationException::withMessages(['token' => 'Generate a token before enabling the receiver.']);
        }

        $values = ['enabled' => $enabled];
        if (array_key_exists('n8n_webhook_url', $data)) {
            $values['n8n_webhook_url'] = $data['n8n_webhook_url'];
        }
        if (array_key_exists('receiver_company_id', $data)) {
            $values['receiver_company_id'] = $data['receiver_company_id'];
        }
        if ($token !== null) {
            $values['token_hash'] = hash('sha256', $token);
        }

        $query->upsert([['id' => YapePilotSettings::ID] + $values], ['id'], array_keys($values));

        return $this->show();
    }
}
