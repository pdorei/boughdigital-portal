<?php

namespace App\Services\Clients;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientRelease;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Notifications\PortalNotifier;
use App\Services\Realtime\RealtimeSignals;
use App\Services\Reporting\SurveyService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Nothing new appears in a client's portal without their own Team Leader.
 * Emails have the outbox and pieces have the delivery workflow; surveys,
 * documents and tasks pass here. An Admin or Super Admin can only ask.
 */
class ClientReleaseService
{
    public function __construct(private TeamLeaderService $leaders, private PortalNotifier $notifier, private ActivityLogger $activity, private RealtimeSignals $signals) {}

    /**
     * Shows the subject at once when the client's Team Leader asks, and
     * otherwise leaves it waiting for them.
     */
    public function request(Client $client, ?User $user, string $type, string $label, ?int $subjectId = null): ClientRelease
    {
        return DB::transaction(function () use ($client, $user, $type, $label, $subjectId) {
            Client::query()->lockForUpdate()->findOrFail($client->id);
            $waiting = ClientRelease::query()->whereBelongsTo($client)->where('type', $type)->where('subject_id', $subjectId)->where('status', 'waiting')->first();
            $release = $waiting ?? ClientRelease::query()->create([
                'workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'type' => $type, 'subject_id' => $subjectId, 'label' => mb_substr($label, 0, 300), 'status' => 'waiting', 'requested_by' => $user?->id,
            ]);
            $leader = $this->leaders->for($client);
            if ($user && $leader?->is($user)) {
                return $this->release($release, $user);
            }
            if (! $waiting) {
                $this->activity->log(ActivityEvent::ClientReleaseRequested, $client->workspace, $user, $release, ['name' => $client->name, 'label' => $release->label]);
                $text = $leader ? "\"{$release->label}\" waits for your approval before {$client->name} can see it." : "\"{$release->label}\" for {$client->name} is on hold. {$this->leaders->problem($client)}";
                $this->notifier->send($client->workspace_id, $leader ? [$leader] : $this->notifier->managers($client->workspace_id), 'release.waiting', $text, 'inbox?tab=outbox', (string) $release->id);
                $this->signals->topic($client->workspace_id, 'outbox');
            }

            return $release;
        });
    }

    /** Waiting requests for the clients this person can open. */
    public function waiting(Workspace $workspace, User $user): Collection
    {
        abort_unless($user->hasPermission('inbox.outbox.view', $workspace), 403);
        $rows = ClientRelease::query()->whereBelongsTo($workspace)->where('status', 'waiting')->whereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id'))
            ->with(['client', 'client.teamLeader:id,name', 'requester:id,name'])->oldest('id')->get();
        $problems = $this->leaders->problems($rows->pluck('client')->unique('id')->values());

        return $rows->map(fn (ClientRelease $release) => [
            'id' => $release->id, 'type' => $release->type, 'label' => $release->label, 'client' => $release->client->only(['id', 'name', 'slug']), 'requested_by' => $release->requester?->name ?? 'Automatic', 'created_at' => $release->created_at?->toISOString(),
            'problem' => $problems[$release->client_id], 'team_leader' => $problems[$release->client_id] ? null : $release->client->teamLeader?->name,
            'can' => ['decide' => $problems[$release->client_id] === null && $release->client->team_leader_id === $user->id && $user->hasPermission('inbox.outbox.approve', $workspace), 'withdraw' => $release->requested_by === $user->id],
        ]);
    }

    public function decide(Workspace $workspace, User $user, int $id, bool $approve, ?string $note = null): ClientRelease
    {
        return DB::transaction(function () use ($workspace, $user, $id, $approve, $note) {
            $release = ClientRelease::query()->whereBelongsTo($workspace)->with('client.workspace')->lockForUpdate()->findOrFail($id);
            abort_unless($user->canAccessClient($release->client_id, $workspace->id) || $user->isSuperAdmin(), 404);
            if ($problem = $this->leaders->problem($release->client)) {
                throw ValidationException::withMessages(['team_leader' => "$problem An Admin has to choose one first."]);
            }
            abort_unless($user->hasPermission('inbox.outbox.approve', $workspace) && $release->client->team_leader_id === $user->id, 403, 'Only the Team Leader responsible for this client can decide this.');
            $this->ensureWaiting($release);
            if ($approve) {
                return $this->release($release, $user);
            }
            $release->update(['status' => 'declined', 'decided_by' => $user->id, 'decided_at' => now(), 'note' => $note ?: null]);
            $this->activity->log(ActivityEvent::ClientReleaseDeclined, $workspace, $user, $release, ['name' => $release->client->name, 'label' => $release->label]);
            $this->notifier->send($workspace->id, [$release->requested_by], 'release.declined', "\"{$release->label}\" was not shown to {$release->client->name}.".($note ? " $note" : ''), 'inbox?tab=outbox', (string) $release->id);

            return $release;
        });
    }

    /** The person who asked changed their mind, or what was asked about is gone. */
    public function withdraw(Client $client, string $type, ?int $subjectId): void
    {
        ClientRelease::query()->whereBelongsTo($client)->where('type', $type)->where('subject_id', $subjectId)->where('status', 'waiting')->update(['status' => 'withdrawn', 'decided_at' => now()]);
    }

    private function ensureWaiting(ClientRelease $release): void
    {
        if ($release->status !== 'waiting') {
            throw ValidationException::withMessages(['status' => 'This was already decided.']);
        }
    }

    private function release(ClientRelease $release, User $leader): ClientRelease
    {
        $client = $release->client;
        $subject = match ($release->type) {
            'document' => ClientDocument::query()->whereBelongsTo($client)->find($release->subject_id),
            'task' => Task::query()->whereBelongsTo($client)->find($release->subject_id),
            default => $client,
        };
        if (! $subject) {
            throw ValidationException::withMessages(['status' => 'What this is about no longer exists.']);
        }
        $release->update(['status' => 'released', 'decided_by' => $leader->id, 'decided_at' => now()]);
        if ($release->type === 'survey') {
            // Resolved here, because the survey service asks for releases itself.
            app(SurveyService::class)->open($client, $release->requester ?? $leader);
        } else {
            // The requester may not be the one who can write this row, so the workspace does it after the decision above.
            DatabaseContext::forWorkspace($client->workspace_id, fn () => $subject->forceFill(['visible_to_client' => true])->save());
        }
        if ($release->type === 'document') {
            $this->notifier->send($client->workspace_id, $this->notifier->members($client->workspace_id, UserRole::Client, $client), 'document.shared', "A document was shared with you: \"{$subject->title}\".", 'client-reports', (string) $release->id);
        }
        $this->activity->log(ActivityEvent::ClientReleaseApproved, $client->workspace, $leader, $release, ['name' => $client->name, 'label' => $release->label]);
        $this->signals->topic($client->workspace_id, 'outbox');

        return $release;
    }
}
