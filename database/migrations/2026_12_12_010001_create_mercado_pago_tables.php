<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pgm_mp_connections', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->primary();
            $table->string('merchant_id', 32)->unique();
            $table->text('access_token');
            $table->text('refresh_token');
            $table->timestamp('expires_at');
            $table->boolean('live');
            $table->timestamps();
        });
        Schema::create('pgm_mp_oauth_states', function (Blueprint $table) {
            $table->string('state_hash', 64)->primary();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->text('verifier')->nullable();
            $table->timestamp('expires_at')->index();
        });
        Schema::create('pgm_mp_checkouts', function (Blueprint $table) {
            $table->string('reference', 64)->primary();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('invoice_id')->index();
            $table->string('merchant_id', 32);
            $table->unsignedBigInteger('amount_minor');
            $table->boolean('live');
            $table->string('preference_id')->nullable();
            $table->text('checkout_url')->nullable();
            $table->string('provider_payment_id', 32)->nullable()->unique();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->string('status', 24)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pgm_mp_checkouts');
        Schema::dropIfExists('pgm_mp_oauth_states');
        Schema::dropIfExists('pgm_mp_connections');
    }
};
