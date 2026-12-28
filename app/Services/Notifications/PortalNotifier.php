<?php

namespace App\Services\Notifications;

use App\Enums\UserRole;
use App\Jobs\Notifications\SendNotificationCopies;
use App\Models\Client;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\Workspace;
use App\Services\Realtime\RealtimeSignals;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Collection;

/**
 * In-portal notifications. The dedupe key names one occurrence of an event, so
 * retries never notify twice. A link is only a path: opening it is authorized
 * like any other request.
 */
class PortalNotifier
{
    /** About a person. The Slack channel is shared, so these only go to the portal and by email. */
    private const NOT_IN_SLACK = ['writer.score_drop', 'writer.no_work', 'writer.no_improvement'];

    public function __construct(private RealtimeSignals $signals) {}

    /** @param iterable<User|int|null> $recipients */
    public function send(int $workspaceId, iterable $recipients, string $event, string $text, ?string $path, string $key): void
    {
        // Written for other people, whose rows the sender may not see.
        DatabaseContext::forWorkspace($workspaceId, function () use ($workspaceId, $recipients, $event, $text, $path, $key): void {
            $ids = collect($recipients)->map(fn ($user) => $user instanceof User ? $user->id : $user)->filter()->unique();
            $users = User::query()->whereIn('id', $ids)->get()->filter(fn (User $user) => $user->belongsToWorkspace($workspaceId));
            $slug = Workspace::query()->whereKey($workspaceId)->value('slug');

            $rows = $users->map(fn (User $user) => [
                'workspace_id' => $workspaceId, 'user_id' => $user->id, 'event' => $event,
                'text' => mb_substr($text, 0, 500), 'path' => $path ? "/$slug/$path" : null,
                'dedupe_key' => "$event:$key", 'created_at' => now(), 'updated_at' => now(),
            ])->values()->all();

            // Only people who had not been told yet, so a repeated event sends no second copy.
            $told = $rows ? UserNotification::query()->toBase()->insertOrIgnoreReturning($rows, ['user_id'])->pluck('user_id') : collect();
            if ($told->isNotEmpty()) {
                $this->signals->users($told->all());
            }
            if ($copies = NotificationCopies::wanted($users->whereIn('id', $told), $workspaceId)) {
                SendNotificationCopies::dispatch($workspaceId, $copies, mb_substr($text, 0, 500), $path ? "/$slug/$path" : null, ! in_array($event, self::NOT_IN_SLACK, true));
            }
        });
    }

    /** People who handle business decisions for the workspace: its Admins and the platform owners. */
    public function managers(int $workspaceId): Collection
    {
        return DatabaseContext::forWorkspace($workspaceId, fn () => User::query()->where('is_active', true)->where(fn ($query) => $query
            ->where('role', UserRole::SuperAdmin)
            ->orWhereHas('memberships', fn ($m) => $m->where('workspace_id', $workspaceId)->where('is_active', true)->where('role', UserRole::Admin)))
            ->pluck('id'));
    }

    /** Super Admins only, for what an Admin may not decide. */
    public function owners(int $workspaceId): Collection
    {
        return DatabaseContext::forWorkspace($workspaceId, fn () => User::query()->where('is_active', true)->where('role', UserRole::SuperAdmin)->pluck('id'));
    }

    /** Active members with a role; limited to a client's grants for the roles that need them. */
    public function members(int $workspaceId, UserRole $role, ?Client $client = null): Collection
    {
        return DatabaseContext::forWorkspace($workspaceId, fn () => User::query()->where('is_active', true)
            ->whereHas('memberships', fn ($m) => $m->where('workspace_id', $workspaceId)->where('is_active', true)->where('role', $role))
            ->when($client && ! $role->canAccessAllWorkspaceClients(), fn ($query) => $query
                ->whereHas('clientAccess', fn ($c) => $c->where('clients.id', $client->id)))
            ->pluck('id'));
    }
}
