<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('read_at')->nullable();
            $table->unique(['actor_id', 'recipient_id', 'kind'], 'social_notifications_pair_kind_unique');
            $table->index(['recipient_id', 'id'], 'social_notifications_history');
            $table->index(['recipient_id', 'read_at', 'id'], 'social_notifications_unread');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_notifications');
    }
};
