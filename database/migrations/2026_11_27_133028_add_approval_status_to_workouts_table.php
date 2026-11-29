<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            // Тренировка, созданная менеджером, ждёт подтверждения тренером.
            // Существующие тренировки уже согласованы, поэтому по умолчанию "approved".
            $table->string('approval_status')->default('approved')->after('cancelled_at');
            $table->timestamp('approved_at')->nullable()->after('approval_status');
            $table->index('approval_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->dropIndex(['approval_status']);
            $table->dropColumn(['approval_status', 'approved_at']);
        });
    }
};
