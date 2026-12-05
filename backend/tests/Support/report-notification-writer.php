<?php

use App\Models\User;
use App\Services\ModerationService;
use App\Services\SocialNotificationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$driver = config('database.default');
$connection = config("database.connections.$driver");
if (! $app->environment('testing') || ! in_array($driver, ['pgsql', 'mysql'], true)
    || env('VYBE_DISPOSABLE_TEST_DB') !== '1' || ! str_ends_with($connection['database'], '_test')
    || ! in_array($connection['host'], ['127.0.0.1', 'localhost', '::1'], true) || ! empty($connection['url'])) {
    exit(2);
}
$actor = User::findOrFail((int) $argv[2]);
echo "ready\n";
flush();
try {
    if ($argv[1] === 'count') {
        echo 'boundary:'.(app(SocialNotificationService::class)->unread($actor)['read_through_id'] ?? 'none')."\n";
    } elseif ($argv[1] === 'bulk') {
        app(SocialNotificationService::class)->read($actor, $argv[3], true);
    } elseif ($argv[1] === 'resolve') {
        app(ModerationService::class)->resolve($actor, (int) $argv[3], 'hide', null);
    } elseif ($argv[1] === 'dismiss') {
        app(ModerationService::class)->dismiss($actor, (int) $argv[3], null);
    } else {
        exit(2);
    }
    echo "committed\n";
} catch (HttpResponseException $error) {
    if ($error->getResponse()->getStatusCode() !== 409) {
        exit(3);
    }
    echo "conflict\n";
}
