<?php

namespace App\Services\Queue;

use App\Models\Workspace;
use App\Services\Notifications\PortalNotifier;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/** Whether background work is moving, and what failed. */
class QueueHealth
{
    private const WORKER = 'portal.queue.worker_seen';

    private const SCHEDULER = 'portal.queue.scheduler_seen';

    /** Nobody has seen a worker or the scheduler for this long: something is wrong. */
    private const LATE_MINUTES = 5;

    private int $lastSeen = 0;

    public function __construct(private PortalNotifier $notifier) {}

    /** @return list<string> every queue the portal uses, the most urgent first */
    public static function names(): array
    {
        return array_values(array_unique([...config('portal.queues'), config('upwork.queue')]));
    }

    public function workerSeen(): void
    {
        // Workers look for work many times a second; writing that down twice a minute is enough.
        if (now()->timestamp - $this->lastSeen >= 30) {
            $this->lastSeen = now()->timestamp;
            Cache::put(self::WORKER, $this->lastSeen, now()->addDays(7));
        }
    }

    public function schedulerSeen(): void
    {
        Cache::put(self::SCHEDULER, now()->timestamp, now()->addDays(7));
    }

    /** @return list<array{label: string, seen_at: ?string, ok: bool}> empty when jobs run at once, without a worker */
    public function processes(): array
    {
        $state = function (string $label, string $key): array {
            $time = ($seen = Cache::get($key)) ? Carbon::createFromTimestamp($seen) : null;

            return ['label' => $label, 'seen_at' => $time?->toISOString(), 'ok' => $time !== null && $time->gt(now()->subMinutes(self::LATE_MINUTES))];
        };

        return config('queue.default') === 'sync' ? [] : [$state('Worker', self::WORKER), $state('Scheduler', self::SCHEDULER)];
    }

    public function show(): array
    {
        return [
            'driver' => config('queue.default'),
            'processes' => $this->processes(),
            'queues' => array_map(fn (string $name) => ['name' => $name, 'waiting' => rescue(fn () => Queue::size($name), null, false)], self::names()),
            'failed' => DB::table('failed_jobs')->latest('id')->limit(25)->get()->map(fn ($row) => $this->failure($row))->all(),
            'failed_total' => DB::table('failed_jobs')->count(),
        ];
    }

    public function retry(string $uuid): void
    {
        abort_unless(DB::table('failed_jobs')->where('uuid', $uuid)->exists(), 404);
        Artisan::call('queue:retry', ['id' => [$uuid]]);
    }

    public function forget(string $uuid): void
    {
        abort_unless(DB::table('failed_jobs')->where('uuid', $uuid)->delete(), 404);
    }

    /** Tells the people who can act, once an hour for each kind of work. */
    public function reportFailure(JobFailed $event): void
    {
        $payload = $event->job->payload();
        $workspaceId = $payload['databaseContext'][2] ?? null;
        if (! $workspaceId) {
            return;
        }
        rescue(fn () => $this->notifier->send($workspaceId, $this->notifier->managers($workspaceId), 'queue.failed',
            'Background work failed: '.self::label($event->job->resolveName()).'. It can be tried again under Admin, System.', null, self::label($event->job->resolveName()).':'.now()->format('Y-m-d-H')));
    }

    private function failure(object $row): array
    {
        $payload = json_decode($row->payload, true) ?: [];
        $workspaceId = $payload['databaseContext'][2] ?? null;

        return [
            'id' => $row->uuid, 'job' => self::label($payload['displayName'] ?? 'Job'), 'queue' => $row->queue,
            'workspace' => $workspaceId ? Workspace::query()->whereKey($workspaceId)->value('name') : null,
            // The kind of error only. Messages can quote client text or SQL.
            'reason' => class_basename(Str::before(Str::before($row->exception, "\n"), ':')),
            'failed_at' => Carbon::parse($row->failed_at)->toISOString(),
        ];
    }

    private static function label(string $class): string
    {
        return Str::ucfirst(Str::lower(Str::headline(class_basename($class))));
    }
}
