<?php

use App\Enums\UserRole;
use App\Jobs\Upwork\CatchUpUpworkJobs;
use App\Jobs\Upwork\ExpireUpworkItems;
use App\Jobs\Upwork\FireUpworkDiscovery;
use App\Models\User;
use App\Services\Upwork\UpworkRunService;
use App\Services\Upwork\UpworkSubmissionService;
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

    User::query()->updateOrCreate(
        ['email' => $email],
        [
            'workspace_id' => null,
            'name' => $name,
            'password' => $password,
            'role' => UserRole::SuperAdmin,
            'is_active' => true,
        ],
    );

    $this->info("Super admin {$email} is ready.");

    return self::SUCCESS;
})->purpose('Create or update the first platform-level super admin without hard-coded credentials');

/*
| Upwork automation. Laravel never calls Upwork: it fires the Claude discovery
| task (only when automation is on, the task is set up, the interval has
| passed and no run is still open), then scores what the task saves.
| Submissions are fired only from the portal's Apply confirmation.
*/
Schedule::call(function (): void {
    $runs = app(UpworkRunService::class);
    $runs->timeOutStale();
    app(UpworkSubmissionService::class)->expireStale();

    if ($runs->isDue()) {
        FireUpworkDiscovery::dispatch('schedule');
    }
})->everyMinute()->name('upwork:discover')->withoutOverlapping();

Schedule::job(new ExpireUpworkItems)->everyTenMinutes()->name('upwork:expire')->withoutOverlapping();
Schedule::job(new CatchUpUpworkJobs)->everyTenMinutes()->name('upwork:catch-up')->withoutOverlapping();
