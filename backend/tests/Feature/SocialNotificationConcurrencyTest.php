<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FollowService;
use App\Services\SocialNotificationService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\MigrationTestCase;

class SocialNotificationConcurrencyTest extends MigrationTestCase
{
    private array $workers = [];

    private function worker(User $actor, User $recipient): Process
    {
        $flags = config('database.default') === 'pgsql' ? ['-d', 'extension=pdo_pgsql'] : [];
        $process = new Process([PHP_BINARY, ...$flags, base_path('tests/Support/notification-writer.php'), (string) $actor->id, (string) $recipient->id], base_path(), timeout: 30);
        $this->workers[] = $process;
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'ready')), 'Worker reached independent DB connection.');

        return $process;
    }

    private function network(): bool
    {
        if (config('database.default') === 'sqlite') {
            $this->markTestSkipped('Independent committed writers require disposable PostgreSQL/MySQL; in-memory SQLite cannot share this database.');
        }

        return true;
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public static function directions(): array
    {
        return [[false, false], [true, false], [false, true]];
    }

    #[DataProvider('directions')]
    public function test_concurrent_duplicate_and_opposing_follows(bool $opposite, bool $refollow): void
    {
        if (! $this->network()) {
            return;
        }
        [$a, $b] = User::factory()->count(2)->create()->all();
        $original = null;
        if ($refollow) {
            app(FollowService::class)->change($a, $b->id, true);
            $id = app(SocialNotificationService::class)->unread($b)['read_through_id'];
            app(SocialNotificationService::class)->read($b, $id);
            $original = DB::table('social_notifications')->first();
            app(FollowService::class)->change($a, $b->id, false);
        }
        DB::beginTransaction();
        User::whereKey(min($a->id, $b->id))->lockForUpdate()->first();
        $first = $this->worker($a, $b);
        $second = $this->worker($opposite ? $b : $a, $opposite ? $a : $b);
        usleep(100000);
        $this->assertTrue($first->isRunning());
        $this->assertTrue($second->isRunning());
        DB::commit();
        $this->assertSame(0, $first->wait(), $first->getErrorOutput());
        $this->assertSame(0, $second->wait(), $second->getErrorOutput());
        $this->assertDatabaseCount('user_follows', $opposite ? 2 : 1);
        $this->assertDatabaseCount('social_notifications', $opposite ? 2 : 1);
        if ($refollow) {
            $this->assertEquals($original, DB::table('social_notifications')->first());
        }
    }

    public function test_arrival_waiting_on_bulk_read_remains_unread(): void
    {
        if (! $this->network()) {
            return;
        }
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        app(FollowService::class)->change($a, $b->id, true);
        $boundary = app(SocialNotificationService::class)->unread($b)['read_through_id'];
        DB::beginTransaction();
        User::whereKey($b->id)->lockForUpdate()->first();
        $arrival = $this->worker($c, $b);
        usleep(100000);
        $this->assertTrue($arrival->isRunning());
        app(SocialNotificationService::class)->read($b, $boundary, true);
        DB::commit();
        $this->assertSame(0, $arrival->wait(), $arrival->getErrorOutput());
        $this->assertSame(1, app(SocialNotificationService::class)->unread($b)['unread_count']);
        $this->assertDatabaseHas('social_notifications', ['actor_id' => $c->id, 'recipient_id' => $b->id, 'read_at' => null]);
    }
}
