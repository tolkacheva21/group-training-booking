<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('records', function (Blueprint $table) {
            $table->string('attendance', 10)->nullable();
        });

        Schema::create('booking_cancellations', function (Blueprint $table) {
            $table->unsignedBigInteger('record_id')->primary();
            $table->foreignId('workout_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('cancelled_by_visitor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_cancellations');
        Schema::table('records', function (Blueprint $table) {
            $table->dropColumn('attendance');
        });
    }
};
