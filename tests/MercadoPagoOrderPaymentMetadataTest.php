<?php

namespace Modules\PaymentGatewayManager\Tests;

use Modules\PaymentGatewayManager\Support\MercadoPagoOrderPaymentMetadata;
use PHPUnit\Framework\TestCase;

final class MercadoPagoOrderPaymentMetadataTest extends TestCase
{
    public function test_only_the_single_accredited_attempt_supplies_payment_details(): void
    {
        $order = ['status' => 'processed', 'status_detail' => 'accredited'];
        $generic = ['payment_source' => 'gateway', 'payment_processor' => 'mercado_pago'];
        $this->assertSame($generic, MercadoPagoOrderPaymentMetadata::fromVerifiedOrder($order));

        $approved = [
            'id' => 'PAY01KRH48XW8BK3FA8XHBHKXZFFJ',
            'status' => 'processed',
            'status_detail' => 'accredited',
            'payment_method' => ['id' => 'visa', 'type' => 'debit_card', 'last_four_digits' => '1234'],
        ];
        $rejected = [
            'id' => 'PAYREJECTED', 'status' => 'failed', 'status_detail' => 'rejected',
            'payment_method' => ['id' => 'master', 'type' => 'credit_card'],
        ];
        $order['transactions']['payments'] = [$rejected, $approved];
        $this->assertSame($generic + [
            'provider_transaction_id' => $approved['id'],
            'payment_method_code' => 'visa',
            'payment_method_type' => 'debit_card',
        ], MercadoPagoOrderPaymentMetadata::fromVerifiedOrder($order));

        $order['transactions']['payments'][] = array_replace($approved, ['id' => 'PAYOTHER']);
        $this->assertSame($generic, MercadoPagoOrderPaymentMetadata::fromVerifiedOrder($order));

        $approved['payment_method'] = ['id' => 'account_money'];
        $order['transactions']['payments'] = [$approved];
        $this->assertSame($generic + [
            'provider_transaction_id' => $approved['id'],
            'payment_method_code' => 'account_money',
        ], MercadoPagoOrderPaymentMetadata::fromVerifiedOrder($order));
        $this->assertSame([], MercadoPagoOrderPaymentMetadata::fromVerifiedOrder(array_replace($order, ['status' => 'created'])));
    }
}
