<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_activity_settings', function (Blueprint $table): void {
            $table->unsignedBigInteger('share_watched_after_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_activity_settings', fn (Blueprint $table) => $table->dropColumn('share_watched_after_id'));
    }
};
