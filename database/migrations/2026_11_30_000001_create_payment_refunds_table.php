<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            // The original record ID stays available after the booking is deleted.
            $table->unsignedBigInteger('record_id')->primary();
            $table->decimal('amount', 10, 2);
            $table->timestamp('refunded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
