<?php

namespace Modules\PaymentGatewayManager\Lifecycle;

use InvoiceShelf\Modules\Contracts\DataCleanup as DataCleanupContract;
use Illuminate\Support\Facades\DB;

final class DataCleanup implements DataCleanupContract
{
    public function cleanup(): void
    {
        DB::table('pgm_mp_checkouts')->delete();
        DB::table('pgm_mp_oauth_states')->delete();
        DB::table('pgm_mp_connections')->delete();
        foreach (['pgm_plin_review_notices', 'pgm_wallet_receivers'] as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }

        DB::table('pgm_yape_payment_notices')->delete();
        DB::table('pgm_yape_test_notices')->delete();
        DB::table('pgm_yape_demo_payments')->delete();
        DB::table('pgm_yape_pilot_settings')->delete();
    }
}
