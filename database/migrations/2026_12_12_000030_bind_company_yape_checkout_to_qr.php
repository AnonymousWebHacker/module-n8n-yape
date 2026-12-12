<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pgm_yape_demo_payments', function (Blueprint $table): void {
            $table->string('qr_binding', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pgm_yape_demo_payments', function (Blueprint $table): void {
            $table->dropColumn('qr_binding');
        });
    }
};
