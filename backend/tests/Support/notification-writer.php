<?php

use App\Models\User;
use App\Services\FollowService;
use Illuminate\Contracts\Console\Kernel;

// Independent committed-writer fixture; never accepts a target database from argv.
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
$actor = User::findOrFail((int) $argv[1]);
echo "ready\n";
flush();
app(FollowService::class)->change($actor, (int) $argv[2], true);
echo "committed\n";
