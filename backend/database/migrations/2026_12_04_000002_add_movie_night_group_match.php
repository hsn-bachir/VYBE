<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movie_nights', function (Blueprint $table): void {
            $table->json('match_release')->nullable();
        });
        Schema::create('movie_night_match_consents', function (Blueprint $table): void {
            $table->foreignId('movie_night_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('epoch');
            $table->primary(['movie_night_id', 'user_id']);
        });
        Schema::table('movie_ratings', function (Blueprint $table): void {
            $table->index(['user_id', 'updated_at', 'id'], 'movie_ratings_group_match_recent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movie_night_match_consents');
        Schema::table('movie_ratings', function (Blueprint $table): void {
            $table->dropIndex('movie_ratings_group_match_recent');
        });
        Schema::table('movie_nights', function (Blueprint $table): void {
            $table->dropColumn('match_release');
        });
    }
};
