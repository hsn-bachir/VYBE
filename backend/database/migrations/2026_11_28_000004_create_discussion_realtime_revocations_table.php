<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discussion_realtime_delivery_locks', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('name', 32)->unique();
        });
        DB::table('discussion_realtime_delivery_locks')->insert([
            'id' => 1,
            'name' => 'global',
        ]);

        Schema::create('discussion_realtime_revocations', function (Blueprint $table): void {
            $table->id();
            $table->string('scope_key', 160)->unique();
            // Intentionally not a foreign key: a deleted user may still have a live socket to terminate.
            $table->unsignedBigInteger('user_id')->index();
            $table->foreignId('discussion_room_id')->nullable()
                ->constrained('discussion_rooms')->cascadeOnDelete();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error_code', 120)->nullable();
            $table->timestamps();
            $table->index(['discussion_room_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discussion_realtime_revocations');
        Schema::dropIfExists('discussion_realtime_delivery_locks');
    }
};
