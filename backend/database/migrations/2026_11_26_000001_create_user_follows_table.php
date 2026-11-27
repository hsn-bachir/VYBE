<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE TABLE user_follows (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                follower_id INTEGER NOT NULL,
                followed_id INTEGER NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT user_follows_follower_fk FOREIGN KEY (follower_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT user_follows_followed_fk FOREIGN KEY (followed_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT user_follows_no_self CHECK (follower_id <> followed_id)
            )');
        } else {
            Schema::create('user_follows', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('follower_id');
                $table->foreignId('followed_id');
                $table->timestamp('created_at')->useCurrent();
                $table->foreign('follower_id', 'user_follows_follower_fk')->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('followed_id', 'user_follows_followed_fk')->references('id')->on('users')->cascadeOnDelete();
            });
            if (DB::getDriverName() !== 'mysql') {
                DB::statement('ALTER TABLE user_follows ADD CONSTRAINT user_follows_no_self CHECK (follower_id <> followed_id)');
            }
        }
        Schema::table('user_follows', function (Blueprint $table): void {
            $table->unique(['follower_id', 'followed_id'], 'user_follows_pair_unique');
            $table->index(['follower_id', 'created_at', 'id'], 'user_follows_following_order');
            $table->index(['followed_id', 'created_at', 'id'], 'user_follows_followers_order');
        });
        if (DB::getDriverName() === 'mysql') {
            // MySQL forbids CHECKs on columns participating in cascading FK actions.
            foreach (['INSERT' => 'insert', 'UPDATE' => 'update'] as $event => $suffix) {
                DB::unprepared("CREATE TRIGGER user_follows_no_self_{$suffix} BEFORE {$event} ON user_follows
                    FOR EACH ROW BEGIN
                        IF NEW.follower_id = NEW.followed_id THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Self-follow is not allowed.';
                        END IF;
                    END");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_follows');
    }
};
