<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_sentiments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('review_id')->unique()->constrained('reviews')->cascadeOnDelete();
            $table->char('body_sha256', 64);
            $table->uuid('request_id');
            $table->string('status', 16)->default('pending');
            $table->string('label', 16)->nullable();
            $table->decimal('confidence', 5, 4)->nullable();
            $table->string('provider', 32)->nullable();
            $table->string('api_version', 32)->nullable();
            $table->string('model_version', 64)->nullable();
            $table->timestamp('consented_at');
            $table->timestamp('analyzed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_sentiments');
    }
};
