<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_workout', function (Blueprint $table) {
            $table->foreignId('inventory_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workout_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->primary(['inventory_id', 'workout_id']);
            $table->index('workout_id');
        });

        DB::table('inventory_workout')->insertUsing(
            ['inventory_id', 'workout_id', 'quantity'],
            DB::table('workouts')
                ->select('inventory_id', 'id', 'inventory_quantity')
                ->whereNotNull('inventory_id')
                ->where('inventory_quantity', '>', 0)
        );

        Schema::table('workouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('inventory_id');
            $table->dropColumn('inventory_quantity');
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_workout')->select('workout_id')->groupBy('workout_id')->havingRaw('count(*) > 1')->exists()) {
            throw new LogicException('Нельзя вернуть прежнюю схему: есть тренировки с несколькими видами инвентаря.');
        }

        Schema::table('workouts', function (Blueprint $table) {
            $table->foreignId('inventory_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('inventory_quantity')->nullable();
        });

        foreach (DB::table('inventory_workout')->orderBy('workout_id')->lazy() as $item) {
            DB::table('workouts')->where('id', $item->workout_id)->update([
                'inventory_id' => $item->inventory_id,
                'inventory_quantity' => $item->quantity,
            ]);
        }

        Schema::dropIfExists('inventory_workout');
    }
};
