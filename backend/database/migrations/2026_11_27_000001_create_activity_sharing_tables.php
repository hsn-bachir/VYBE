<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_activity_settings', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->boolean('share_reviews')->default(false);
            $table->boolean('share_ratings')->default(false);
            $table->boolean('share_collections')->default(false);
            $table->timestamps();
        });

        Schema::create('social_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('kind', ['review', 'rating', 'collection']);
            $table->unsignedBigInteger('source_id');
            $table->timestamp('occurred_at')->useCurrent();
            $table->unique(['kind', 'source_id']);
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_activities');
        Schema::dropIfExists('user_activity_settings');
    }
};
