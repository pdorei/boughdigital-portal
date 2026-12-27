<?php

namespace App\Services\Clients;

use App\Enums\ActivityEvent;
use App\Enums\ClientStatus;
use App\Enums\OutboxStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\OutboxApproval;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Messaging\OutboxService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Realtime\RealtimeSignals;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who may approve for a client. The name on the client is not enough: the
 * account and the membership must be active, the role must still be Team
 * Leader and the client must still be open to them. Nobody is ever assigned
 * automatically; until an Admin chooses someone, client emails are held.
 */
class TeamLeaderService
{
    public function __construct(private PortalNotifier $notifier, private ActivityLogger $activity, private RealtimeSignals $signals) {}

    public function for(Client $client): ?User
    {
        return $this->problem($client) === null ? User::query()->find($client->team_leader_id) : null;
    }

    public function problem(Client $client): ?string
    {
        return $this->problems(collect([$client]))[$client->id];
    }

    /**
     * Why each client has nobody to approve for it, or null when it has.
     *
     * @param  Collection<int, Client>  $clients  of one workspace
     * @return array<int, ?string>
     */
    public function problems(Collection $clients): array
    {
        if ($clients->isEmpty()) {
            return [];
        }
        $workspaceId = $clients->first()->workspace_id;

        // Read for the workspace, because most people may not see a colleague's membership or clients.
        return DatabaseContext::forWorkspace($workspaceId, function () use ($clients, $workspaceId) {
            $people = User::query()->whereIn('id', $clients->pluck('team_leader_id')->filter())
                ->with(['memberships' => fn ($q) => $q->where('workspace_id', $workspaceId), 'clientAccess' => fn ($q) => $q->where('user_client_access.workspace_id', $workspaceId)->whereIn('clients.id', $clients->pluck('id'))->select('clients.id')])
                ->get()->keyBy('id');

            return $clients->mapWithKeys(function (Client $client) use ($people) {
                $person = $people->get($client->team_leader_id);
                $member = $person?->memberships->first();

                return [$client->id => match (true) {
                    ! $person => 'No Team Leader is assigned.',
                    ! $person->is_active => "The account of {$person->name} is inactive.",
                    ! $member?->is_active => "{$person->name} is no longer an active member of this workspace.",
                    $member->role !== UserRole::TeamLeader => "{$person->name} is no longer a Team Leader.",
                    ! $person->clientAccess->contains('id', $client->id) => "{$person->name} can no longer open this client.",
                    default => null,
                }];
            })->all();
        });
    }

    /** Clients nobody can approve for. The same rule as problems(), for lists and counts. */
    public function missing(Builder $clients): Builder
    {
        return $clients->whereNotExists(fn ($query) => $query->from('users')->whereColumn('users.id', 'clients.team_leader_id')->where('users.is_active', true)
            ->join('workspace_user', fn ($join) => $join->on('workspace_user.user_id', 'users.id')->on('workspace_user.workspace_id', 'clients.workspace_id')->where('workspace_user.is_active', true)->where('workspace_user.role', UserRole::TeamLeader))
            ->join('user_client_access', fn ($join) => $join->on('user_client_access.user_id', 'users.id')->on('user_client_access.client_id', 'clients.id')->on('user_client_access.workspace_id', 'clients.workspace_id')));
    }

    public function missingCount(Workspace $workspace): int
    {
        return DatabaseContext::forWorkspace($workspace, fn () => $this->missing(Client::query()->whereBelongsTo($workspace)->where('status', ClientStatus::Active))->count());
    }

    /**
     * After a client or a member changed: emails nobody can approve any more
     * are held, and held ones are released for the new Team Leader to read.
     * Approvals are withdrawn, never deleted.
     *
     * @param  Collection<int, Client>  $clients  of one workspace
     */
    public function refresh(Collection $clients, ?User $actor = null): void
    {
        if ($clients->isEmpty()) {
            return;
        }
        $workspace = $clients->first()->workspace;
        $problems = $this->problems($clients);
        $this->signals->topic($workspace->id, 'outbox');

        DatabaseContext::forWorkspace($workspace, function () use ($clients, $problems, $workspace, $actor): void {
            foreach ($clients as $client) {
                $emails = fn () => OutboxMessage::query()->where('client_id', $client->id);
                $withdraw = fn (string $reason, $query) => OutboxApproval::query()->whereNull('revoked_at')->whereIn('outbox_message_id', $query->select('id'))->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
                if ($problems[$client->id] === null) {
                    $stale = fn () => $emails()->where('status', OutboxStatus::Approved)->whereDoesntHave('approvals', fn ($q) => $q->whereNull('revoked_at')->where('approved_by', $client->team_leader_id));
                    $ids = $stale()->pluck('id');
                    $withdraw('The Team Leader changed.', OutboxMessage::query()->whereIn('id', $ids));
                    $this->logMoved($workspace, $actor, $ids, OutboxStatus::Waiting);
                    OutboxMessage::query()->whereIn('id', $ids)->update(['status' => OutboxStatus::Waiting]);
                    // Emails held only because nobody could approve them can now be approved.
                    $this->logMoved($workspace, $actor, $emails()->where('status', OutboxStatus::Held)->where('held_reason', OutboxService::NO_LEADER)->pluck('id'), OutboxStatus::Waiting);
                    $emails()->where('status', OutboxStatus::Held)->where('held_reason', OutboxService::NO_LEADER)->update(['status' => OutboxStatus::Waiting, 'held_reason' => null]);

                    continue;
                }
                $ids = $emails()->whereIn('status', [OutboxStatus::Waiting, OutboxStatus::Approved])->pluck('id');
                $withdraw('The Team Leader can no longer approve for this client.', OutboxMessage::query()->whereIn('id', $ids));
                $this->logMoved($workspace, $actor, $ids, OutboxStatus::Held);
                OutboxMessage::query()->whereIn('id', $ids)->update(['status' => OutboxStatus::Held, 'held_reason' => OutboxService::NO_LEADER]);
                if ($client->status !== ClientStatus::Active) {
                    continue;
                }
                $held = $ids->count() ? " {$ids->count()} ".($ids->count() === 1 ? 'email is' : 'emails are').' on hold.' : '';
                $this->notifier->send($workspace->id, $this->notifier->managers($workspace->id), 'client.no_team_leader', "{$client->name} needs a Team Leader. {$problems[$client->id]}$held", "clients/{$client->slug}", "$client->id:".md5($problems[$client->id]).':'.now()->format('Y-m-d-H-i'));
                $this->activity->log(ActivityEvent::ClientWithoutLeader, $workspace, $actor, $client, ['name' => $client->name, 'reason' => $problems[$client->id], 'emails_held' => $ids->count()]);
            }
        });
    }

    /** @param iterable<int> $workspaceIds */
    public function memberChanged(User $user, iterable $workspaceIds, ?User $actor = null): void
    {
        foreach ($workspaceIds as $id) {
            $clients = DatabaseContext::forWorkspace($id, fn () => Client::query()->with('workspace')->where('workspace_id', $id)->where('team_leader_id', $user->id)->get());
            $this->refresh($clients, $actor);
        }
    }

    /** Before the change: which emails move by themselves because of their Team Leader, and from what. */
    private function logMoved(Workspace $workspace, ?User $actor, Collection $ids, OutboxStatus $to): void
    {
        OutboxMessage::query()->whereIn('id', $ids)->get()->each(fn (OutboxMessage $email) => $this->activity->moved(
            $to === OutboxStatus::Held ? ActivityEvent::OutboxHeld : ActivityEvent::OutboxEdited, $workspace, $actor, $email, $email->status, $to, ['subject' => $email->subject, 'reason' => 'Team Leader changed']));
    }
}
