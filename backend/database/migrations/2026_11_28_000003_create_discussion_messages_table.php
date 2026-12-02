<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discussion_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('discussion_room_id')->constrained('discussion_rooms')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->uuid('client_nonce');
            $table->string('visibility', 16)->default('visible');
            $table->timestamp('hidden_at')->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('moderation_reason', 1000)->nullable();
            $table->timestamps();
            $table->unique(['discussion_room_id', 'user_id', 'client_nonce'], 'discussion_messages_idempotency_unique');
            $table->index(['discussion_room_id', 'visibility', 'id'], 'discussion_messages_room_visibility_index');
            $table->index(['user_id', 'created_at', 'id']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE discussion_messages ADD CONSTRAINT discussion_messages_visibility_check CHECK (visibility IN ('visible', 'hidden'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('discussion_messages');
    }
};
