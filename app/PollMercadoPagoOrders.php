<?php

namespace Modules\PaymentGatewayManager;

use Illuminate\Console\Command;
use Modules\PaymentGatewayManager\Support\MercadoPagoService;

final class PollMercadoPagoOrders extends Command
{
    protected $signature = 'pgm:mercado-pago-poll-orders';

    protected $description = 'Reconcile due Mercado Pago Orders checkouts';

    public function handle(MercadoPagoService $provider): int
    {
        $this->info('Orders queried: '.$provider->pollOrders());

        return self::SUCCESS;
    }
}
