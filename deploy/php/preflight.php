<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

$root = '/app';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$stage = 'application';

try {
    $app->make(Kernel::class)->bootstrap();
    $core = ($argv[1] ?? null) === 'core';
    if (! $app->environment('production') || config('app.debug') || blank(config('app.key'))) {
        throw new RuntimeException;
    }

    $stage = 'verified hosted PostgreSQL';
    $connection = DB::connection();
    $host = $connection->getConfig('host');
    if ($connection->getDriverName() !== 'pgsql'
        || ! is_string($host) || ! str_ends_with(strtolower($host), '.neon.tech')
        || str_ends_with($connection->getDatabaseName(), '_test')
        || $connection->getConfig('sslmode') !== 'verify-full') {
        throw new RuntimeException;
    }
    $trustStore = $connection->getConfig('sslrootcert') ?: getenv('PGSSLROOTCERT');
    if (! is_string($trustStore) || ! is_readable($trustStore)) {
        throw new RuntimeException;
    }
    // libpq verifies TLS at the Neon proxy. pg_stat_ssl describes the proxy's
    // separate hop to PostgreSQL, so it is not proof of the client transport.
    $connection->getPdo();
    $tables = $core ? ['users', 'jobs', 'failed_jobs', 'discussion_rooms'] : ['movies'];
    foreach ($tables as $table) {
        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            throw new RuntimeException;
        }
    }
    if ($connection->getSchemaBuilder()->hasTable($core ? 'movies' : 'users')) {
        throw new RuntimeException;
    }

    $stage = 'Redis logical databases and persistence';
    $databases = $core ? ['cache' => 1, 'sessions' => 2, 'coordination' => 3, 'broadcasts' => 6]
        : ['cache' => 4, 'coordination' => 5];
    foreach ($databases as $name => $database) {
        $redis = Redis::connection($name);
        if (! preg_match('/(?:^|\s)db='.$database.'(?:\s|$)/', (string) $redis->command('client', ['info']))) {
            throw new RuntimeException;
        }
    }
    $redis = Redis::connection('cache');
    foreach (['appendonly' => 'yes', 'appendfsync' => 'always', 'maxmemory-policy' => 'noeviction'] as $key => $expected) {
        if (! in_array($expected, $redis->command('config', ['get', $key]), true)) {
            throw new RuntimeException;
        }
    }

    $stage = $core ? 'Core integration configuration' : 'Catalog integration configuration';
    if ($core) {
        $credentials = config('firebase.projects.'.config('firebase.default').'.credentials');
        if (! is_string($credentials) || ! is_readable($credentials)
            || blank(config('movie_catalog.token')) || config('cache.default') !== 'redis'
            || config('session.driver') !== 'redis' || ! config('session.secure')
            || config('queue.default') !== 'database'
            || config('discussions.realtime.queue_connection') !== 'redis-broadcasts'
            || ! app(App\Services\DiscussionRealtime::class)->configured()) {
            throw new RuntimeException;
        }
    } elseif (blank(config('catalog.tmdb_token')) || blank(config('catalog.internal_token'))
        || config('cache.default') !== 'redis') {
        throw new RuntimeException;
    }
    echo "Ready: application, hosted PostgreSQL TLS, required tables, Redis and integration configuration.\n";
} catch (Throwable) {
    fwrite(STDERR, "Production preflight failed during {$stage}. Check service configuration.\n");
    exit(1);
}
