<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pgm_mp_checkouts', function (Blueprint $table) {
            $table->unsignedSmallInteger('poll_attempts')->default(0);
            $table->timestamp('next_poll_at')->nullable();
            $table->index(['live', 'status', 'next_poll_at'], 'pgm_mp_poll_due');
        });
    }

    public function down(): void
    {
        Schema::table('pgm_mp_checkouts', function (Blueprint $table) {
            $table->dropIndex('pgm_mp_poll_due');
            $table->dropColumn(['poll_attempts', 'next_poll_at']);
        });
    }
};
