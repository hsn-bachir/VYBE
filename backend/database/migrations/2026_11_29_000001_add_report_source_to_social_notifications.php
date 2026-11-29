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
            $this->sqliteRebuild(true);
        } else {
            Schema::table('social_notifications', function (Blueprint $table): void {
                $table->unsignedBigInteger('actor_id')->nullable()->change();
                $table->foreignId('report_id')->nullable()->constrained('reports')->cascadeOnDelete();
                $table->unique(['report_id', 'recipient_id', 'kind'], 'social_notifications_report_unique');
            });
            DB::statement("ALTER TABLE social_notifications ADD CONSTRAINT social_notifications_kind_check CHECK (kind IN ('follow', 'report_reviewed'))");
            // MySQL forbids CHECK expressions referencing cascading FK columns.
            if (DB::getDriverName() !== 'mysql') {
                DB::statement('ALTER TABLE social_notifications ADD CONSTRAINT social_notifications_source_check CHECK ('.$this->sourceCheck().')');
            }
        }
    }

    public function down(): void
    {
        if (DB::table('social_notifications')->where('kind', '<>', 'follow')->orWhereNull('actor_id')->orWhereNotNull('report_id')->exists()) {
            throw new RuntimeException('Cannot roll back report notifications while system history exists. Use forward recovery.');
        }
        if (DB::getDriverName() === 'sqlite') {
            $this->sqliteRebuild(false);
        } else {
            $drop = DB::getDriverName() === 'mysql' ? 'DROP CHECK' : 'DROP CONSTRAINT';
            DB::statement("ALTER TABLE social_notifications $drop social_notifications_kind_check");
            if (DB::getDriverName() !== 'mysql') {
                DB::statement('ALTER TABLE social_notifications DROP CONSTRAINT social_notifications_source_check');
            }
            Schema::table('social_notifications', function (Blueprint $table): void {
                $table->dropForeign(['report_id']);
                $table->dropUnique('social_notifications_report_unique');
                $table->dropColumn('report_id');
                $table->unsignedBigInteger('actor_id')->nullable(false)->change();
            });
        }
    }

    private function sourceCheck(): string
    {
        return "(kind = 'follow' AND actor_id IS NOT NULL AND report_id IS NULL) OR (kind = 'report_reviewed' AND actor_id IS NULL AND report_id IS NOT NULL)";
    }

    private function sqliteRebuild(bool $upgrade): void
    {
        // Keep AUTOINCREMENT's high-water mark even if the latest row was deleted.
        $sequence = (int) DB::table('sqlite_sequence')->where('name', 'social_notifications')->value('seq');
        $actorNullability = $upgrade ? '' : ' NOT NULL';
        $report = $upgrade ? ', report_id INTEGER NULL REFERENCES reports(id) ON DELETE CASCADE, CONSTRAINT social_notifications_source_check CHECK ('.$this->sourceCheck().')' : '';
        DB::statement('CREATE TABLE social_notifications_rebuild (
            id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
            recipient_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            actor_id INTEGER'.$actorNullability.' REFERENCES users(id) ON DELETE CASCADE,
            kind VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            read_at DATETIME NULL'.$report.')');
        DB::statement('INSERT INTO social_notifications_rebuild (id, recipient_id, actor_id, kind, created_at, read_at)
            SELECT id, recipient_id, actor_id, kind, created_at, read_at FROM social_notifications');
        Schema::drop('social_notifications');
        Schema::rename('social_notifications_rebuild', 'social_notifications');
        Schema::table('social_notifications', function (Blueprint $table) use ($upgrade): void {
            $table->unique(['actor_id', 'recipient_id', 'kind'], 'social_notifications_pair_kind_unique');
            $table->index(['recipient_id', 'id'], 'social_notifications_history');
            $table->index(['recipient_id', 'read_at', 'id'], 'social_notifications_unread');
            if ($upgrade) {
                $table->unique(['report_id', 'recipient_id', 'kind'], 'social_notifications_report_unique');
            }
        });
        DB::table('sqlite_sequence')->updateOrInsert(['name' => 'social_notifications'], ['seq' => max($sequence, (int) DB::table('sqlite_sequence')->where('name', 'social_notifications')->value('seq'))]);
    }
};
