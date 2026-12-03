<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movie_nights', function (Blueprint $table): void {
            $table->unsignedBigInteger('notification_sequence')->default(0);
        });
        if (DB::getDriverName() === 'sqlite') {
            $this->sqliteRebuild(true);
        } else {
            Schema::table('social_notifications', function (Blueprint $table): void {
                $table->foreignId('movie_night_id')->nullable()->constrained('movie_nights')->cascadeOnDelete();
                $table->foreignId('movie_night_invitation_id')->nullable()->constrained('movie_night_invitations')->cascadeOnDelete();
                $table->unsignedBigInteger('movie_night_event_sequence')->nullable();
                $this->indexes($table);
            });
            $this->replaceChecks(true);
        }
    }

    public function down(): void
    {
        if (DB::table('social_notifications')->whereNotNull('movie_night_id')->orWhereNotNull('movie_night_invitation_id')
            ->orWhereNotNull('movie_night_event_sequence')->orWhere('kind', 'like', 'movie_night_%')->exists()) {
            throw new RuntimeException('Cannot roll back Movie Night notifications while event history exists. Use forward recovery.');
        }
        if (DB::getDriverName() === 'sqlite') {
            $this->sqliteRebuild(false);
        } else {
            $this->replaceChecks(false);
            Schema::table('social_notifications', function (Blueprint $table): void {
                $table->dropForeign(['movie_night_id']);
                $table->dropForeign(['movie_night_invitation_id']);
                $table->dropUnique('social_notifications_movie_event_unique');
                $table->dropIndex('social_notifications_movie_invitation_index');
                $table->dropColumn(['movie_night_id', 'movie_night_invitation_id', 'movie_night_event_sequence']);
            });
        }
        Schema::table('movie_nights', function (Blueprint $table): void {
            $table->dropColumn('notification_sequence');
        });
    }

    private function kinds(bool $upgrade): string
    {
        $kinds = ['follow', 'report_reviewed'];
        if ($upgrade) {
            $kinds = array_merge($kinds, ['movie_night_invitation', 'movie_night_invitation_accepted', 'movie_night_invitation_declined',
                'movie_night_winner_selected', 'movie_night_cancelled', 'movie_night_rescheduled']);
        }

        return "kind IN ('".implode("','", $kinds)."')";
    }

    private function source(bool $upgrade): string
    {
        $legacy = "((kind = 'follow' AND actor_id IS NOT NULL AND report_id IS NULL) OR (kind = 'report_reviewed' AND actor_id IS NULL AND report_id IS NOT NULL))";
        if (! $upgrade) {
            return $legacy;
        }
        $invitationKinds = "('movie_night_invitation','movie_night_invitation_accepted','movie_night_invitation_declined')";
        $eventKinds = "('movie_night_winner_selected','movie_night_cancelled','movie_night_rescheduled')";

        return "($legacy AND movie_night_id IS NULL AND movie_night_invitation_id IS NULL AND movie_night_event_sequence IS NULL)
            OR (actor_id IS NULL AND report_id IS NULL AND movie_night_id IS NOT NULL
                AND movie_night_event_sequence IS NOT NULL AND movie_night_event_sequence > 0
                AND ((kind IN $invitationKinds AND movie_night_invitation_id IS NOT NULL)
                    OR (kind IN $eventKinds AND movie_night_invitation_id IS NULL)))";
    }

    private function replaceChecks(bool $upgrade): void
    {
        $drop = DB::getDriverName() === 'mysql' ? 'DROP CHECK' : 'DROP CONSTRAINT';
        DB::statement("ALTER TABLE social_notifications $drop social_notifications_kind_check");
        DB::statement('ALTER TABLE social_notifications ADD CONSTRAINT social_notifications_kind_check CHECK ('.$this->kinds($upgrade).')');
        // MySQL forbids source CHECKs involving cascading foreign-key columns.
        if (DB::getDriverName() !== 'mysql') {
            DB::statement('ALTER TABLE social_notifications DROP CONSTRAINT social_notifications_source_check');
            DB::statement('ALTER TABLE social_notifications ADD CONSTRAINT social_notifications_source_check CHECK ('.$this->source($upgrade).')');
        }
    }

    private function indexes(Blueprint $table): void
    {
        $table->unique(['movie_night_id', 'movie_night_event_sequence', 'recipient_id', 'kind'], 'social_notifications_movie_event_unique');
        $table->index('movie_night_invitation_id', 'social_notifications_movie_invitation_index');
    }

    private function sqliteRebuild(bool $upgrade): void
    {
        $sequence = (int) DB::table('sqlite_sequence')->where('name', 'social_notifications')->value('seq');
        $columns = $upgrade ? ', movie_night_id INTEGER NULL REFERENCES movie_nights(id) ON DELETE CASCADE,
            movie_night_invitation_id INTEGER NULL REFERENCES movie_night_invitations(id) ON DELETE CASCADE,
            movie_night_event_sequence INTEGER NULL' : '';
        DB::statement('CREATE TABLE social_notifications_rebuild (
            id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
            recipient_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            actor_id INTEGER NULL REFERENCES users(id) ON DELETE CASCADE,
            report_id INTEGER NULL REFERENCES reports(id) ON DELETE CASCADE,
            kind VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            read_at DATETIME NULL'.$columns.',
            CONSTRAINT social_notifications_kind_check CHECK ('.$this->kinds($upgrade).'),
            CONSTRAINT social_notifications_source_check CHECK ('.$this->source($upgrade).'))');
        DB::statement('INSERT INTO social_notifications_rebuild (id, recipient_id, actor_id, report_id, kind, created_at, read_at)
            SELECT id, recipient_id, actor_id, report_id, kind, created_at, read_at FROM social_notifications');
        Schema::drop('social_notifications');
        Schema::rename('social_notifications_rebuild', 'social_notifications');
        Schema::table('social_notifications', function (Blueprint $table) use ($upgrade): void {
            $table->unique(['actor_id', 'recipient_id', 'kind'], 'social_notifications_pair_kind_unique');
            $table->unique(['report_id', 'recipient_id', 'kind'], 'social_notifications_report_unique');
            $table->index(['recipient_id', 'id'], 'social_notifications_history');
            $table->index(['recipient_id', 'read_at', 'id'], 'social_notifications_unread');
            if ($upgrade) {
                $this->indexes($table);
            }
        });
        DB::table('sqlite_sequence')->updateOrInsert(['name' => 'social_notifications'], ['seq' => max($sequence,
            (int) DB::table('sqlite_sequence')->where('name', 'social_notifications')->value('seq'))]);
    }
};
