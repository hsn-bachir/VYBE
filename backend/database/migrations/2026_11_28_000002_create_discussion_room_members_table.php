<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discussion_room_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('discussion_room_id')->constrained('discussion_rooms')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->default('active');
            $table->timestamp('joined_at');
            $table->timestamp('left_at')->nullable();
            $table->timestamp('moderated_at')->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('moderation_reason', 1000)->nullable();
            $table->timestamps();
            $table->unique(['discussion_room_id', 'user_id']);
            $table->index(['user_id', 'status', 'left_at']);
            $table->index(['discussion_room_id', 'status', 'left_at', 'id'], 'discussion_members_room_status_index');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE discussion_room_members ADD CONSTRAINT discussion_room_members_status_check CHECK (status IN ('active', 'muted', 'banned'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('discussion_room_members');
    }
};
