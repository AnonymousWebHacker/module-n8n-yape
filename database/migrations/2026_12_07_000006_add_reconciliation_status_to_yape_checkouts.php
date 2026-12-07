<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pgm_yape_demo_payments', function (Blueprint $table): void {
            $table->string('status', 32)->default('awaiting_code');
            $table->string('review_reason', 64)->nullable();
        });

        Schema::table('pgm_yape_pilot_settings', function (Blueprint $table): void {
            $table->unsignedInteger('receiver_company_id')->nullable();
        });

        Schema::create('pgm_yape_payment_notices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedInteger('company_id');
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('occurred_at');
            $table->char('code_digest', 64);
            $table->string('status', 32)->default('pending');
            $table->string('matched_checkout_token', 64)->nullable()->index();
            $table->unsignedInteger('payment_id')->nullable()->unique();
            $table->string('review_reason', 64)->nullable();
            $table->timestamps();
            $table->index(['status', 'amount_minor', 'occurred_at'], 'pgm_yape_notice_match_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pgm_yape_payment_notices');
        Schema::table('pgm_yape_pilot_settings', function (Blueprint $table): void {
            $table->dropColumn('receiver_company_id');
        });
        Schema::table('pgm_yape_demo_payments', function (Blueprint $table): void {
            $table->dropColumn(['status', 'review_reason']);
        });
    }
};
