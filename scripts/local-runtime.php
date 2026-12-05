<?php

use App\Services\DiscussionRealtime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Predis\Client;

function probeRedis(bool $core): array
{
    $cache = config('cache.default');
    $session = $core ? config('session.driver') : null;
    $redisBroadcasts = $core && config('discussions.realtime.enabled')
        && config('discussions.realtime.queue_connection') === 'redis-broadcasts';
    $result = ['cache' => $cache, 'session' => $session, 'redis' => 'disabled', 'redisEndpoint' => null];
    if ($cache !== 'redis' && $session !== 'redis' && ! $redisBroadcasts) {
        return $result;
    }
    if (config('database.redis.client') !== 'predis' || ! class_exists(Client::class)) {
        return array_replace($result, ['redis' => 'Predis unavailable, run composer install and select REDIS_CLIENT=predis']);
    }

    $expected = $core ? ['cache' => 1, 'sessions' => 2, 'coordination' => 3] : ['cache' => 4, 'coordination' => 5];
    $needsCache = $cache === 'redis';
    if (! $needsCache) {
        unset($expected['cache'], $expected['coordination']);
    }
    if ($session !== 'redis') {
        unset($expected['sessions']);
    }
    if ($redisBroadcasts) {
        $expected['broadcasts'] = 6;
    }
    $endpoint = null;
    foreach ($expected as $name => $db) {
        $connection = config('database.redis.'.$name);
        if (! is_array($connection) || (int) $connection['database'] !== $db
            || ! in_array($connection['host'], ['127.0.0.1', 'localhost', '::1'], true)
            || $connection['scheme'] !== 'tcp' || $connection['port'] < 1 || $connection['port'] > 65535) {
            return array_replace($result, ['redis' => 'expected a loopback endpoint with isolated VYBE databases']);
        }
        $currentEndpoint = $connection['host'].':'.$connection['port'];
        if ($endpoint !== null && $currentEndpoint !== $endpoint) {
            return array_replace($result, ['redis' => 'configured Redis connections target different endpoints']);
        }
        $endpoint = $currentEndpoint;
        try {
            $redis = Redis::connection($name);
            $client = $redis->command('client', ['info']);
            if (! preg_match('/(?:^|\s)db='.$db.'(?:\s|$)/', (string) $client)) {
                return array_replace($result, ['redis' => 'selected Redis database differs from configuration']);
            }
            $policy = $redis->command('config', ['GET', 'maxmemory-policy']);
            if (! is_array($policy) || ! in_array('noeviction', $policy, true)) {
                return array_replace($result, ['redis' => 'configure the dedicated Redis service with noeviction']);
            }
            if ($name === 'broadcasts') {
                $appendOnly = $redis->command('config', ['GET', 'appendonly']);
                if (! is_array($appendOnly) || ! in_array('yes', $appendOnly, true)) {
                    return array_replace($result, ['redis' => 'enable append-only persistence for the Redis broadcast queue']);
                }
            }
            $key = 'runtime-probe:'.bin2hex(random_bytes(8));
            $redis->setex($key, 10, 'ok');
            $redis->del($key);
        } catch (Throwable) {
            return array_replace($result, ['redis' => 'unavailable or unable to write, check the Redis service and memory']);
        }
    }

    return array_replace($result, ['redis' => 'ready', 'redisEndpoint' => $endpoint]);
}

// Read effective Laravel configuration without printing credentials.
// Probe the configured database, whether local or hosted. Never migrate or seed here.
// The launcher enforces a wall-clock timeout for the entire probe process.
$root = $argv[1] ?? '';
$core = ($argv[2] ?? '') === 'core';

try {
    if (getenv('PGCONNECT_TIMEOUT') === false || getenv('PGCONNECT_TIMEOUT') === '') {
        putenv('PGCONNECT_TIMEOUT=8');
    }
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $connection = DB::connection();
    $db = $connection->getConfig();
    $hosts = array_merge((array) ($db['host'] ?? []), (array) ($db['read']['host'] ?? []), (array) ($db['write']['host'] ?? []));
    $local = $db['driver'] === 'sqlite' || ($hosts !== [] && array_diff($hosts, ['localhost', '127.0.0.1', '::1']) === []);
    $database = 'unavailable';
    $jobs = false;
    try {
        $connection->selectOne('SELECT 1', [], false);
        $schema = $connection->getSchemaBuilder();
        $tables = $core ? ['users', 'reviews', 'review_sentiments', 'discussion_rooms'] : ['movies'];
        $database = collect($tables)->every(fn ($table) => $schema->hasTable($table)) ? 'ready' : 'migrations needed';
    } catch (Throwable) {
        $database = 'unavailable';
    }

    if ($core && $database === 'ready') {
        try {
            $queueDatabase = config('queue.connections.database.connection');
            $queueConnection = DB::connection($queueDatabase ?: null);
            $jobs = $queueConnection->getSchemaBuilder()->hasTable(config('queue.connections.database.table', 'jobs'));
        } catch (Throwable) {
            $jobs = false;
        }
    }

    $result = [
        'url' => config('app.url'),
        'keyReady' => filled(config('app.key')),
        'database' => $database,
        'databaseLocation' => $local ? 'local' : 'remote',
        'providerReady' => filled(config($core ? 'movie_catalog.token' : 'catalog.tmdb_token')),
    ] + probeRedis($core);
    if ($core) {
        $azure = config('services.azure_language');
        $credentials = config('firebase.projects.'.config('firebase.default').'.credentials');
        $result += [
            'frontend' => config('app.frontend_url'),
            'catalog' => config('movie_catalog.url'),
            'firebase' => config('firebase_auth.mode') === 'firebase',
            'firebaseReady' => filled(config('firebase_auth.project_id'))
                && (is_array($credentials) || (is_string($credentials) && is_readable($credentials))),
            'realtimeEnabled' => (bool) config('discussions.realtime.enabled'),
            'realtimeReady' => app(DiscussionRealtime::class)->configured(),
            'reverbCommand' => array_key_exists('reverb:start', $app->make(Kernel::class)->all()),
            'reverbHost' => config('reverb.servers.reverb.host'),
            'reverbPort' => config('reverb.servers.reverb.port'),
            'broadcastConnection' => config('discussions.realtime.queue_connection'),
            'broadcastQueue' => config('discussions.realtime.queue'),
            'jobsReady' => $jobs,
            'sentimentReady' => filled($azure['key']) && $azure['api_version'] === '2025-11-01'
                && preg_match('~^https://[a-z0-9.-]+\.cognitiveservices\.azure\.com/?$~i', (string) $azure['endpoint']) === 1,
            'cinemasReady' => filled(config('geoapify.key')),
            'smtp' => config('mail.default') === 'smtp',
        ];
    } else {
        $result['serviceTokenReady'] = filled(config('catalog.internal_token'));
    }

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    fwrite(STDERR, "Unable to read Laravel runtime configuration. Check Composer dependencies and local configuration.\n");
    exit(1);
}
