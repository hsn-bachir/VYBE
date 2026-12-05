<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discussion_rooms', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('tmdb_id')->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'updated_at', 'id']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE discussion_rooms ADD CONSTRAINT discussion_rooms_status_check CHECK (status IN ('open', 'closed'))");
            DB::statement('ALTER TABLE discussion_rooms ADD CONSTRAINT discussion_rooms_tmdb_id_check CHECK (tmdb_id BETWEEN 1 AND 2147483647)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('discussion_rooms');
    }
};
