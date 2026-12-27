<?php

use App\Enums\PlatformIntegrationProvider;
use App\Jobs\Connectors\ReadMailbox;
use App\Jobs\Connectors\ReadSearchFigures;
use App\Jobs\Connectors\ReadXeroLedger;
use App\Jobs\Connectors\ReadXeroPayments;
use App\Jobs\Connectors\SyncTrackerSheets;
use App\Jobs\Connectors\TakeDomainSnapshots;
use App\Jobs\Money\DraftInvoiceReminders;
use App\Jobs\Money\DraftMonthlyInvoices;
use App\Jobs\People\CheckWriters;
use App\Jobs\People\PullUpdates;
use App\Jobs\Reporting\AskDueSurveys;
use App\Jobs\Reporting\CheckKeywordPositions;
use App\Jobs\Reporting\DraftKeywordReports;
use App\Jobs\Sales\SendDueOutreach;
use App\Jobs\Upwork\DiscoverUpworkJobs;
use App\Jobs\Upwork\ExpireUpworkItems;
use App\Jobs\Upwork\ReadUpworkActivity;
use App\Models\Workspace;
use App\Services\Connectors\ServiceConnections;
use App\Services\Money\FxService;
use App\Services\Platform\McpCallLog;
use App\Services\Queue\QueueHealth;
use App\Services\Retention\ProviderDataSweep;
use App\Services\Semrush\SemrushClient;
use App\Services\Upwork\UpworkCapabilities;
use App\Services\Upwork\UpworkJobDiscoveryService;
use App\Services\Upwork\UpworkManualCheckService;
use App\Services\Upwork\UpworkOAuthService;
use App\Services\Users\UserService;
use App\Services\Web\PageUnavailable;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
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
| Upwork automatic checking is OFF unless the server allows it: isDue() returns
| false while config('upwork.automatic_checking') is false, so this entry never
| starts a search. Jobs are found with the manual "Check for new jobs", which
| is queued and run by the queue:drain worker below.
*/
$platform = fn (Closure $run) => fn () => DatabaseContext::forPlatform($run);

Schedule::call($platform(function (): void {
    if (app(UpworkJobDiscoveryService::class)->isDue()) {
        DiscoverUpworkJobs::dispatch('schedule');
    }
}))->everyMinute()->name('upwork:discover')->withoutOverlapping();

// Replies, outcomes and contracts: every read is off until it is approved (UpworkCapabilities).
Schedule::call($platform(function (): void {
    if (UpworkCapabilities::allowed() !== []) {
        ReadUpworkActivity::dispatch();
    }
}))->everyFifteenMinutes()->name('upwork:activity')->withoutOverlapping();

// Data of Upwork and Semrush may be kept for a limited time only. In the scheduler itself, because a queue that stands still must not keep it longer.
Schedule::call($platform(fn () => app(ProviderDataSweep::class)->due()))->hourlyAt(25)->name('platform:expired-provider-data')->withoutOverlapping(60);

Schedule::job(new ExpireUpworkItems)->everyFiveMinutes()->name('upwork:expire')->withoutOverlapping();

/*
| A manual check nobody picked up within 30 minutes is marked failed
| ("worker not running"), so it stops blocking new checks. This runs in the
| scheduler itself, not on the queue, because a stuck queue is the problem.
*/
Schedule::call($platform(function (): void {
    app(UpworkManualCheckService::class)->abandonStale();
}))->everyFiveMinutes()->name('upwork:abandon-stale-checks')->withoutOverlapping();

/*
| Upwork refresh tokens expire two weeks after their last use. With automation
| off nothing would use the token, so refresh it once it is a week old. A
| refused refresh marks the connection as needing reconnection.
*/
Schedule::call($platform(function (): void {
    app(UpworkOAuthService::class)->refreshIfIdle();
}))->dailyAt('03:15')->name('upwork:token-keepalive')->withoutOverlapping();

/*
| Portal 2027. Each step is queued per active workspace and is safe to repeat:
| the services use unique keys and locks. Emails are only drafted here, except
| planned outreach, which is simulated until PORTAL_OUTBOUND_MAIL=mail.
*/
$eachWorkspace = fn (string $job) => fn () => Workspace::query()->where('is_active', true)->orderBy('id')->pluck('id')->each(fn (int $id) => $job::dispatch($id));

Schedule::call($eachWorkspace(SendDueOutreach::class))->everyMinute()->name('portal:outreach')->withoutOverlapping(10);
Schedule::call($eachWorkspace(DraftInvoiceReminders::class))->hourlyAt(10)->name('portal:invoice-reminders')->withoutOverlapping(30);
Schedule::call($eachWorkspace(DraftMonthlyInvoices::class))->hourlyAt(15)->name('portal:invoice-drafts')->withoutOverlapping(30);
Schedule::call($eachWorkspace(AskDueSurveys::class))->dailyAt('21:30')->name('portal:surveys')->withoutOverlapping(30);
Schedule::call($eachWorkspace(CheckKeywordPositions::class))->hourlyAt(5)->when(fn (): bool => app(SemrushClient::class)->isConfigured())->name('portal:keyword-positions')->withoutOverlapping(30);
Schedule::call($eachWorkspace(CheckWriters::class))->dailyAt('20:30')->name('portal:writer-quality')->withoutOverlapping(30);
Schedule::call($eachWorkspace(TakeDomainSnapshots::class))->dailyAt('18:30')->when(fn (): bool => app(SemrushClient::class)->isConfigured())->name('connectors:domain-snapshots')->withoutOverlapping(60);
Schedule::call($eachWorkspace(PullUpdates::class))->dailyAt('19:30')->name('portal:updates')->withoutOverlapping(30);
Schedule::call($eachWorkspace(DraftKeywordReports::class))->hourlyAt(20)->name('portal:keyword-reports')->withoutOverlapping(30);

// Weekly rates. Repeated through the day, so a moment without an answer does not leave the week empty.
Schedule::call($platform(function (): void {
    try {
        app(FxService::class)->pullWeek(config('portal.fx.source') === 'ecb');
    } catch (PageUnavailable $exception) {
        Log::warning('Exchange rates were not read.', ['reason' => $exception->getMessage()]);
    }
}))->hourlyAt(50)->when(fn (): bool => config('portal.fx.source') === 'ecb' || app(ServiceConnections::class)->owner(PlatformIntegrationProvider::Xero) !== null)->name('portal:exchange-rates')->withoutOverlapping(10);

// Outside accounts belong to one workspace each. Without a connection nothing is queued.
$owner = fn (PlatformIntegrationProvider $provider, string $job) => function () use ($provider, $job): void {
    // Returns nothing: a returned dispatch is only queued when the scheduler lets go of it, at the very end.
    if ($id = app(ServiceConnections::class)->owner($provider)) {
        $job::dispatch($id);
    }
};
Schedule::call($owner(PlatformIntegrationProvider::Google, ReadMailbox::class))->everyMinute()->name('connectors:mail')->withoutOverlapping(10);
Schedule::call($owner(PlatformIntegrationProvider::Google, SyncTrackerSheets::class))->everyFifteenMinutes()->name('connectors:trackers')->withoutOverlapping(30);
Schedule::call($owner(PlatformIntegrationProvider::Google, ReadSearchFigures::class))->dailyAt('18:00')->name('connectors:figures')->withoutOverlapping(60);
Schedule::call($owner(PlatformIntegrationProvider::Xero, ReadXeroPayments::class))->hourlyAt(40)->name('connectors:payments')->withoutOverlapping(30);
Schedule::call($owner(PlatformIntegrationProvider::Xero, ReadXeroLedger::class))->dailyAt('17:30')->name('connectors:ledger')->withoutOverlapping(60);

Schedule::call(fn () => app(McpCallLog::class)->prune())->dailyAt('02:40')->name('mcp:prune-calls')->withoutOverlapping(30);
Schedule::call(fn () => app(QueueHealth::class)->schedulerSeen())->everyMinute()->name('portal:scheduler-seen');
Schedule::command('horizon:snapshot')->everyFiveMinutes()->when(fn (): bool => config('queue.default') === 'redis');

/*
| Production runs on file-only hosting: no supervised worker, only the
| scheduler cron (see docs/deployment.md). With QUEUE_CONNECTION=database the
| scheduler drains the queue every minute; --max-time=50 hands over before the
| next minute's run, withoutOverlapping keeps it to one worker (the lock
| expires after 10 minutes if a worker dies), and DB_QUEUE_RETRY_AFTER (900)
| must stay above the longest job timeout (600) so a running job is never
| picked up twice. Other queue drivers (Redis + Horizon) run their own workers.
*/
Schedule::command('queue:work --queue='.implode(',', QueueHealth::names()).' --stop-when-empty --max-time=50 --tries=1')
    ->everyMinute()
    ->name('queue:drain')
    ->withoutOverlapping(10)
    ->when(fn (): bool => config('queue.default') === 'database');
