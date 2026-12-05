<?php

namespace Tests\Feature;

use App\Models\AdministrativeAction;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminRolePostgresConcurrencyTest extends TestCase
{
    public function test_simultaneous_cross_demotions_leave_one_verified_active_administrator(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! function_exists('proc_open')) {
            $this->markTestSkipped('Requires disposable PostgreSQL and two PHP workers.');
        }
        $this->assertDisposableDatabase();
        Artisan::call('migrate', ['--force' => true]);
        $this->assertSame(0, User::query()->where('role', 'admin')->count(), 'Use an isolated test database.');
        $admins = User::factory()->count(2)->create(['role' => 'admin']);
        $ids = $admins->modelKeys();
        $barrier = tempnam(sys_get_temp_dir(), 'vybe-admin-role-');
        $this->assertIsString($barrier);
        $worker = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$connection = Illuminate\Support\Facades\DB::connection();
if (!$app->environment('testing') || $connection->getDriverName() !== 'pgsql'
    || !in_array($connection->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true)
    || !str_ends_with($connection->getDatabaseName(), '_test') || env('VYBE_DISPOSABLE_TEST_DB') !== '1') {
    exit(2);
}
config(['firebase_auth.mode' => 'legacy', 'discussions.realtime.enabled' => false, 'session.driver' => 'array']);
$actor = App\Models\User::query()->findOrFail($argv[1]);
echo "ready\n";
$deadline = microtime(true) + 10;
do {
    if (file_get_contents($argv[3]) === 'start') {
        try {
            app(App\Services\AdminUserService::class)->role($actor, (int) $argv[2], 'moderator', 'Concurrent demotion', adminPassword: 'password');
            echo "200";
        } catch (Illuminate\Http\Exceptions\HttpResponseException $error) {
            echo $error->getResponse()->getStatusCode();
        }
        exit;
    }
    usleep(10000);
} while (microtime(true) < $deadline);
exit(3);
PHP;
        $processes = [
            new Process([PHP_BINARY, '-r', $worker, (string) $ids[0], (string) $ids[1], $barrier], base_path()),
            new Process([PHP_BINARY, '-r', $worker, (string) $ids[1], (string) $ids[0], $barrier], base_path()),
        ];

        try {
            foreach ($processes as $process) {
                $process->setTimeout(15);
                $process->start();
            }
            foreach ($processes as $process) {
                $this->assertTrue($process->waitUntil(fn (string $type, string $output) => $type === Process::OUT && str_contains($output, 'ready')));
            }
            file_put_contents($barrier, 'start');
            $statuses = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $statuses[] = (int) str_replace('ready', '', trim($process->getOutput()));
            }
            sort($statuses);
            $this->assertSame([200, 403], $statuses);
            $this->assertSame(1, User::query()->whereKey($ids)->where('role', 'admin')
                ->where('account_status', 'active')->whereNotNull('email_verified_at')->count());
            $this->assertSame(1, AdministrativeAction::query()->whereIn('target_id', $ids)->where('action', 'user.role_changed')->count());
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
            unlink($barrier);
            AdministrativeAction::query()->whereIn('target_id', $ids)->delete();
            User::query()->whereKey($ids)->delete();
        }
    }
}
