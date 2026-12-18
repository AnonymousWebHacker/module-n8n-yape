<?php

namespace Modules\PaymentGatewayManager\Support;

final class MercadoPagoOrderPaymentMetadata
{
    /**
     * Extract attributes from an order after the caller verifies its invoice and seller.
     *
     * @return array<string, string>
     */
    public static function fromVerifiedOrder(array $order): array
    {
        if (($order['status'] ?? null) !== 'processed' || ($order['status_detail'] ?? null) !== 'accredited') {
            return [];
        }

        $metadata = ['payment_source' => 'gateway', 'payment_processor' => 'mercado_pago'];
        $payments = $order['transactions']['payments'] ?? null;
        if (! is_array($payments)) {
            return $metadata;
        }

        $accredited = array_values(array_filter($payments, fn ($payment) => is_array($payment)
            && ($payment['status'] ?? null) === 'processed'
            && ($payment['status_detail'] ?? null) === 'accredited'));
        if (count($accredited) !== 1) {
            return $metadata;
        }

        $payment = $accredited[0];
        $method = $payment['payment_method'] ?? null;
        $id = $payment['id'] ?? null;
        if (is_int($id) && $id > 0) {
            $id = (string) $id;
        }
        if (is_string($id) && preg_match('/\A(?:PAY[A-Z0-9]{1,61}|[0-9]{1,20})\z/', $id) === 1) {
            $metadata['provider_transaction_id'] = $id;
        }
        if (is_array($method)) {
            foreach (['id' => 'payment_method_code', 'type' => 'payment_method_type'] as $field => $attribute) {
                $value = $method[$field] ?? null;
                if (is_string($value) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $value) === 1) {
                    $metadata[$attribute] = $value;
                }
            }
        }

        return $metadata;
    }
}
