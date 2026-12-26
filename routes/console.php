<?php

use App\Jobs\Upwork\DiscoverUpworkJobs;
use App\Jobs\Upwork\ExpireUpworkItems;
use App\Services\Upwork\UpworkJobDiscoveryService;
use App\Services\Upwork\UpworkManualCheckService;
use App\Services\Upwork\UpworkOAuthService;
use App\Services\Users\UserService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('bough:create-super-admin {email} {name}', function (string $email, string $name): int {
    $password = (string) \Laravel\Prompts\password(
        label: 'Password',
        required: true,
        validate: fn (string $value) => strlen($value) >= 12 ? null : 'Use at least 12 characters.',
    );

    app(UserService::class)->promoteFromConsole($email, $name, $password);

    $this->info("Super admin {$email} is ready.");

    return self::SUCCESS;
})->purpose('Create or update the first platform-level super admin without hard-coded credentials');

/*
| Upwork automatic checking is OFF and not available yet: isDue() returns
| false while config('upwork.automatic_checking') is false, so this entry never
| starts a search. Jobs are found with the manual "Check for new jobs", which
| is queued and run by the queue:drain worker below.
*/
Schedule::call(function (): void {
    if (app(UpworkJobDiscoveryService::class)->isDue()) {
        DiscoverUpworkJobs::dispatch('schedule');
    }
})->everyMinute()->name('upwork:discover')->withoutOverlapping();

Schedule::job(new ExpireUpworkItems)->everyFiveMinutes()->name('upwork:expire')->withoutOverlapping();

/*
| A manual check nobody picked up within 30 minutes is marked failed
| ("worker not running"), so it stops blocking new checks. This runs in the
| scheduler itself, not on the queue, because a stuck queue is the problem.
*/
Schedule::call(function (): void {
    app(UpworkManualCheckService::class)->abandonStale();
})->everyFiveMinutes()->name('upwork:abandon-stale-checks')->withoutOverlapping();

/*
| Upwork refresh tokens expire two weeks after their last use. With automation
| off nothing would use the token, so refresh it once it is a week old. A
| refused refresh marks the connection as needing reconnection.
*/
Schedule::call(function (): void {
    app(UpworkOAuthService::class)->refreshIfIdle();
})->dailyAt('03:15')->name('upwork:token-keepalive')->withoutOverlapping();

/*
| Production runs on file-only hosting: no supervised worker, only the
| scheduler cron (see docs/deployment.md). With QUEUE_CONNECTION=database the
| scheduler drains the queue every minute; --max-time=50 hands over before the
| next minute's run, withoutOverlapping keeps it to one worker (the lock
| expires after 10 minutes if a worker dies), and DB_QUEUE_RETRY_AFTER (900)
| must stay above the longest job timeout (600) so a running job is never
| picked up twice. Other queue drivers (Redis + Horizon) run their own workers.
*/
Schedule::command('queue:work --queue='.config('upwork.queue').',default --stop-when-empty --max-time=50 --tries=1')
    ->everyMinute()
    ->name('queue:drain')
    ->withoutOverlapping(10)
    ->when(fn (): bool => config('queue.default') === 'database');
