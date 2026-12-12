<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pgm_wallet_receivers', function (Blueprint $table): void {
            $table->unsignedInteger('company_id')->primary();
            $table->char('receiver_key', 48)->unique();
            $table->char('token_hash', 64)->nullable();
            $table->boolean('enabled')->default(false);
        });

        Schema::create('pgm_plin_review_notices', function (Blueprint $table): void {
            $table->unsignedInteger('company_id');
            $table->uuid('event_id');
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('occurred_at');
            $table->string('operation_reference', 64)->nullable();
            $table->primary(['company_id', 'event_id']);
            $table->index(['company_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pgm_plin_review_notices');
        Schema::dropIfExists('pgm_wallet_receivers');
    }
};
