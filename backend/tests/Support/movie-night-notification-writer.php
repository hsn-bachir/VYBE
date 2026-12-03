<?php

use App\Enums\MovieNightRsvp;
use App\Models\User;
use App\Services\FollowService;
use App\Services\ModerationService;
use App\Services\MovieNights\MovieNightInvitationService;
use App\Services\MovieNights\MovieNightService;
use App\Services\MovieNights\MovieNightTransitions;
use App\Services\SocialNotificationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$driver = config('database.default');
$connection = config('database.connections.'.$driver);
if (! $app->environment('testing') || ! in_array($driver, ['pgsql', 'mysql'], true)
    || ! in_array($connection['host'], ['127.0.0.1', 'localhost', '::1'], true)
    || ! str_ends_with($connection['database'], '_test') || ! empty($connection['url']) || env('VYBE_DISPOSABLE_TEST_DB') !== '1') {
    exit(2);
}
Http::preventStrayRequests();
echo "ready\n";
flush();
$actor = User::findOrFail($argv[2]);
$id = $argv[3];
$value = $argv[4] ?? '';
try {
    $result = match ($argv[1]) {
        'invite' => app(MovieNightInvitationService::class)->create($actor, (int) $id, (int) $value),
        'accept' => app(MovieNightTransitions::class)->respond($actor, (int) $id, MovieNightRsvp::Accepted),
        'decline' => app(MovieNightTransitions::class)->respond($actor, (int) $id, MovieNightRsvp::Declined),
        'cancel' => app(MovieNightService::class)->cancel($actor, (int) $id),
        'reschedule' => app(MovieNightService::class)->update($actor, (int) $id, ['starts_at' => $value]),
        'finalize' => app(MovieNightTransitions::class)->finalize($actor, (int) $id),
        'follow' => app(FollowService::class)->change($actor, (int) $id, true),
        'dismiss' => app(ModerationService::class)->dismiss($actor, (int) $id, null),
        'bulk' => app(SocialNotificationService::class)->read($actor, $id, true),
        'count' => app(SocialNotificationService::class)->unread($actor),
    };
    echo 'done:'.json_encode(['status' => 200, 'data' => $argv[1] === 'count' ? $result : null])."\n";
} catch (HttpExceptionInterface $e) {
    echo 'done:'.json_encode(['status' => $e->getStatusCode()])."\n";
}
