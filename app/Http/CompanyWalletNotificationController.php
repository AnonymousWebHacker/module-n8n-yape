<?php

namespace Modules\PaymentGatewayManager\Http;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\PaymentGatewayManager\Support\YapeReconciliationService;

final class CompanyWalletNotificationController
{
    public function show(Request $request): JsonResponse
    {
        return $this->settingsResponse($this->companyId($request));
    }

    public function update(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'rotate_token' => ['sometimes', 'boolean']]);
        $token = DB::transaction(function () use ($data, $companyId): ?string {
            $query = DB::table('pgm_wallet_receivers');
            $query->insertOrIgnore(['company_id' => $companyId, 'receiver_key' => Str::random(48)]);
            $receiver = $query->where('company_id', $companyId)->lockForUpdate()->first();
            $token = !empty($data['rotate_token']) ? Str::random(64) : null;
            abort_if($data['enabled'] && !$token && !$receiver->token_hash, 422, 'Generate a receiver token before enabling the webhook.');
            $updates = ['enabled' => (bool) $data['enabled']];
            if ($token !== null) {
                $updates['token_hash'] = hash('sha256', $token);
            }
            $query->update($updates);

            return $token;
        });

        return $this->settingsResponse($companyId, $token);
    }

    public function review(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $notices = DB::table('pgm_plin_review_notices')->where('company_id', $companyId)
            ->orderByDesc('occurred_at')->orderByDesc('event_id')->limit(50)
            ->get(['event_id', 'amount_minor', 'occurred_at', 'operation_reference']);

        return response()->json(['data' => $notices])->header('Cache-Control', 'no-store');
    }

    public function receive(Request $request, string $receiverKey, YapeReconciliationService $yape): JsonResponse
    {
        $receiver = DB::table('pgm_wallet_receivers')->where('receiver_key', $receiverKey)->first();
        abort_unless($receiver?->enabled && $receiver->token_hash, 404);
        abort_unless(hash_equals($receiver->token_hash, hash('sha256', $request->bearerToken() ?? '')), 401);
        $data = $request->validate([
            'provider' => ['required', 'in:yape,plin'],
            'event_id' => ['required', 'uuid'],
            'occurred_at' => ['required', 'date'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'currency' => ['required', 'in:PEN'],
            'payment_code' => ['exclude_unless:provider,yape', 'required', 'string', 'regex:/^[0-9]{3}$/D'],
            'operation_reference' => ['exclude_unless:provider,plin', 'nullable', 'string', 'regex:/^[a-zA-Z0-9_.-]{1,64}$/D'],
        ]);
        $companyId = (int) $receiver->company_id;
        if ($data['provider'] === 'yape') {
            $result = $yape->receiveNotice($data, $companyId);

            return response()->json([
                'event_id' => $data['event_id'],
                'status' => 'accepted',
                'payment_state' => $result['status'] === 'review' ? 'review' : (isset($result['payment_id']) ? 'paid' : 'received'),
            ], 202);
        }

        DB::transaction(function () use ($data, $companyId): void {
            $eventId = strtolower($data['event_id']);
            $occurredAt = CarbonImmutable::parse($data['occurred_at'])->utc()->format('Y-m-d H:i:s');
            $reference = $data['operation_reference'] ?? null;
            $query = DB::table('pgm_plin_review_notices');
            $query->insertOrIgnore([
                'company_id' => $companyId,
                'event_id' => $eventId,
                'amount_minor' => $data['amount_minor'],
                'occurred_at' => $occurredAt,
                'operation_reference' => $reference,
            ]);
            $notice = $query->where('company_id', $companyId)->where('event_id', $eventId)->first();
            abort_unless($notice && (int) $notice->amount_minor === (int) $data['amount_minor']
                && $notice->occurred_at === $occurredAt && $notice->operation_reference === $reference, 409);
        });

        return response()->json(['event_id' => $data['event_id'], 'status' => 'accepted', 'payment_state' => 'review'], 202);
    }

    private function settingsResponse(int $companyId, ?string $token = null): JsonResponse
    {
        $receiver = DB::table('pgm_wallet_receivers')->where('company_id', $companyId)->first();
        $response = [
            'enabled' => (bool) ($receiver?->enabled ?? false),
            'has_token' => (bool) $receiver?->token_hash,
            'webhook_url' => $receiver ? route('pgm.wallet.notifications', ['receiverKey' => $receiver->receiver_key]) : null,
            'review_pending' => DB::table('pgm_plin_review_notices')->where('company_id', $companyId)->count(),
        ];
        if ($token !== null) {
            $response['token'] = $token;
        }

        return response()->json($response)->header('Cache-Control', 'no-store');
    }

    private function companyId(Request $request): int
    {
        $id = $request->header('company');
        abort_unless(is_string($id) && ctype_digit($id) && (int) $id > 0, 403);

        $user = $request->user();
        abort_unless($user->companies()->whereKey((int) $id)->where('owner_id', $user->id)->exists(), 403);

        return (int) $id;
    }
}
