<?php

namespace Modules\PaymentGatewayManager\Http;

use Illuminate\Http\JsonResponse;
use Modules\PaymentGatewayManager\Support\YapeReconciliationService;

final class YapePaymentNoticeController
{
    public function __invoke(YapePaymentNoticeRequest $request, YapeReconciliationService $reconciliation): JsonResponse
    {
        $data = $request->validated();
        $result = $reconciliation->receiveNotice($data, (int) $request->attributes->get('receiver_company_id'));

        return response()->json([
            'status' => $result['status'],
            'event_id' => $data['event_id'],
        ], 202);
    }
}
