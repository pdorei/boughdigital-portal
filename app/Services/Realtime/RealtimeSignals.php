<?php

namespace App\Services\Realtime;

use App\Events\PortalChanged;
use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\ClientDocument;
use App\Models\InboxMessage;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\OutboxMessage;
use App\Models\Task;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\UpworkRun;
use App\Models\User;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Live updates for open pages. Changes are collected while a request or job
 * runs and announced once at the end, after the database has them. Without a
 * realtime server nothing is sent and pages work as before.
 */
class RealtimeSignals
{
    /** topic => the permission someone needs to hear about it */
    public const TOPICS = [
        'tasks' => 'operations.tasks.view',
        'delivery' => 'delivery.articles.view',
        'inbox' => 'inbox.messages.view',
        'outbox' => 'inbox.outbox.view',
        'sales' => 'sales.leads.view',
    ];

    private const MODELS = [
        Task::class => 'tasks',
        Article::class => 'delivery',
        ArticleComment::class => 'delivery',
        InboxMessage::class => 'inbox',
        OutboxMessage::class => 'outbox',
        Lead::class => 'sales',
        LeadProposal::class => 'sales',
    ];

    private const UPWORK = [UpworkJob::class, UpworkProposal::class, UpworkRun::class];

    /** The most channels one message may name. */
    private const BATCH = 90;

    /** @var array<string, true> */
    private array $channels = [];

    public static function enabled(): bool
    {
        return ! in_array(config('broadcasting.default'), [null, 'null', 'log'], true);
    }

    /** @return list<class-string<Model>> */
    public static function watched(): array
    {
        return [...array_keys(self::MODELS), ClientDocument::class, ...self::UPWORK];
    }

    public function modelChanged(Model $model): void
    {
        if (in_array($model::class, self::UPWORK, true)) {
            $this->add('platform.upwork');

            return;
        }
        if ($topic = self::MODELS[$model::class] ?? null) {
            $this->topic($model->workspace_id, $topic);
        }
        // A client hears only about what the client portal shows, never that staff are at work.
        $visible = match (true) {
            $model instanceof Article => $model->wasRecentlyCreated || $model->wasChanged(['stage', 'title', 'due_date']),
            $model instanceof Task, $model instanceof ClientDocument => $model->visible_to_client || $model->wasChanged('visible_to_client'),
            default => false,
        };
        if ($visible && $model->client_id) {
            $this->add("workspace.$model->workspace_id.client.$model->client_id");
        }
    }

    public function topic(int $workspaceId, string $topic): void
    {
        $this->add("workspace.$workspaceId.$topic");
    }

    /** @param iterable<int> $userIds */
    public function users(iterable $userIds): void
    {
        foreach ($userIds as $id) {
            $this->add("user.$id");
        }
    }

    /** Sends what was collected. A realtime server that is down never breaks the work itself. */
    public function flush(): void
    {
        $channels = array_keys($this->channels);
        $this->channels = [];
        foreach (array_chunk($channels, self::BATCH) as $batch) {
            try {
                broadcast(new PortalChanged($batch));
            } catch (Throwable $exception) {
                report($exception);

                return;
            }
        }
    }

    /** Whether someone may listen to a topic of a workspace. */
    public static function mayHear(User $user, int $workspaceId, string $topic): bool
    {
        return isset(self::TOPICS[$topic]) && $user->belongsToWorkspace($workspaceId) && $user->hasPermission(self::TOPICS[$topic], $workspaceId);
    }

    public static function mayHearClient(User $user, int $workspaceId, int $clientId): bool
    {
        return $user->belongsToWorkspace($workspaceId) && DatabaseContext::forWorkspace($workspaceId, fn () => $user->canAccessClient($clientId, $workspaceId)
            || ($user->hasPermission('portal.overview.view', $workspaceId) && $user->grantedClients($workspaceId)->whereKey($clientId)->exists()));
    }

    private function add(string $channel): void
    {
        if (self::enabled()) {
            DB::afterCommit(fn () => $this->channels[$channel] = true);
        }
    }
}
