<?php

namespace App\Services\Messaging;

use App\Enums\ActivityEvent;
use App\Enums\MessageChannel;
use App\Enums\OutboxStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\TeamLeaderService;
use App\Services\Connectors\WhatsAppMedia;
use App\Services\Connectors\WhatsAppService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Sales\CommercialEmail;
use App\Services\Sales\LeadService;
use App\Services\Workspaces\WorkspaceStorageService;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every email to a client goes through here. Nothing is sent without an
 * approval from the client's own Team Leader that matches the exact recipient,
 * subject, text and attachments. The rule is checked again at the moment of
 * sending, and a database trigger refuses to mark an unapproved email as sent.
 */
class OutboxService
{
    private const COMMERCIAL = ['follow_up', 'review_request'];

    public const NO_LEADER = 'This client has no team leader to approve it.';

    public function __construct(private ActivityLogger $activity, private PortalNotifier $notifier, private OutboundMail $mail, private TeamLeaderService $leaders, private WorkspaceStorageService $storage) {}

    /**
     * Any part of the portal may draft; drafting never sends. With a source_key
     * the same automatic email is created only once.
     *
     * @param  array{to: string, subject: string, body: string, source: string, source_key?: ?string, document_ids?: array, article_id?: ?int, inbox_message_id?: ?int, channel?: string}  $data
     */
    public function draft(Client $client, ?User $author, array $data): OutboxMessage
    {
        return DB::transaction(function () use ($client, $author, $data) {
            $attributes = [
                'client_id' => $client->id, 'created_by' => $author?->id,
                ...Arr::only($data, ['to', 'subject', 'body', 'source', 'article_id', 'inbox_message_id', 'channel']),
                'document_ids' => $this->documentIds($client, $data['document_ids'] ?? [], $data['channel'] ?? null),
                ...$this->initialStatus($client),
            ];
            $message = filled($data['source_key'] ?? null)
                ? OutboxMessage::query()->createOrFirst(['workspace_id' => $client->workspace_id, 'source_key' => $data['source_key']], $attributes)
                : OutboxMessage::query()->create(['workspace_id' => $client->workspace_id, ...$attributes]);

            if ($message->wasRecentlyCreated) {
                $this->activity->log(ActivityEvent::OutboxDrafted, $client->workspace, $author, $message, ['subject' => $message->subject]);
                $leader = $this->leaders->for($client);
                $to = $leader ? [$leader] : $this->notifier->managers($client->workspace_id);
                $text = $leader ? "An email to {$client->name} is waiting for your approval: {$message->subject}" : "An email to {$client->name} is on hold. {$this->leaders->problem($client)} Subject: {$message->subject}";
                $this->notifier->send($client->workspace_id, $to, 'outbox.waiting', $text, 'inbox?tab=outbox', (string) $message->id);
            }

            return $message;
        });
    }

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $query = $this->visible($workspace, $user)
            ->with(['client:id,workspace_id,name,slug,team_leader_id', 'client.teamLeader:id,name', 'creator:id,name', 'approvals' => fn ($q) => $q->with('approver:id,name')->latest('id')])
            ->when(OutboxStatus::tryFrom((string) ($filters['status'] ?? '')), fn ($query, $status) => $query->where('status', $status))
            ->when(($filters['status'] ?? '') === 'open', fn ($query) => $query->where('status', '!=', OutboxStatus::Sent))
            // What waits for this person: a Team Leader's own clients, or everything for those who watch over it.
            ->when(filter_var($filters['to_approve'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $query->where('status', OutboxStatus::Waiting)
                ->when($user->roleInWorkspace($workspace) === UserRole::TeamLeader, fn ($query) => $query->whereHas('client', fn ($q) => $q->where('team_leader_id', $user->id))))
            ->latest('id');

        return Pagination::paginate($query, $filters);
    }

    public function find(Workspace $workspace, User $user, int $id): OutboxMessage
    {
        return $this->visible($workspace, $user)->findOrFail($id);
    }

    /** Any change to what the client would receive cancels the approval. */
    public function edit(OutboxMessage $message, User $user, array $data): OutboxMessage
    {
        return DB::transaction(function () use ($message, $user, $data) {
            $message = $this->lock($message);
            $this->authorize($user, $message, 'inbox.outbox.create');
            $this->ensureUnsent($message);
            $before = $this->hash($message);
            // A WhatsApp reply only goes to the number that wrote.
            $isEmail = $message->channel !== MessageChannel::Whatsapp->value;
            $message->fill(Arr::only($data, $isEmail ? ['to', 'subject', 'body'] : ['body']));
            if (array_key_exists('document_ids', $data)) {
                $message->document_ids = $this->documentIds($message->client, $data['document_ids'] ?? [], $message->channel);
            }
            if ($this->hash($message) !== $before) {
                $message->approvals()->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_reason' => 'The email was edited after approval.']);
                $message->fill($this->initialStatus($message->client));
            }
            $message->save();
            $this->activity->log(ActivityEvent::OutboxEdited, $message->workspace, $user, $message, ['subject' => $message->subject]);

            return $message;
        });
    }

    /**
     * Only the Team Leader responsible for the client can approve, including for their own email.
     * With $seen, the approval counts only for the text the person had on the screen.
     */
    public function approve(OutboxMessage $message, User $user, ?string $seen = null): OutboxMessage
    {
        return DB::transaction(function () use ($message, $user, $seen) {
            $message = $this->lock($message);
            $this->authorize($user, $message, 'inbox.outbox.approve');
            abort_unless($this->leaders->for($message->client)?->is($user), 403, 'Only the team leader responsible for this client can approve this email.');
            $this->ensureUnsent($message);
            if ($seen !== null && ! hash_equals($this->hash($message), $seen)) {
                throw ValidationException::withMessages(['content_hash' => 'This message was changed since you opened it. Read it again before you approve it.']);
            }
            $message->approvals()->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_reason' => 'Replaced by a new approval.']);
            $message->approvals()->create(['workspace_id' => $message->workspace_id, 'approved_by' => $user->id, 'content_hash' => $this->hash($message)]);
            $message->update(['status' => OutboxStatus::Approved, 'held_reason' => null]);
            $this->activity->log(ActivityEvent::OutboxApproved, $message->workspace, $user, $message, ['subject' => $message->subject]);

            return $message;
        });
    }

    /** One step for the Team Leader, with the same approval and the same gate. If it cannot leave, it is not approved either. */
    public function approveAndSend(OutboxMessage $message, User $user, string $seen): OutboxMessage
    {
        abort_unless($user->hasPermission('inbox.outbox.create', $message->workspace_id), 403);

        return DB::transaction(fn () => $this->send($this->approve($message, $user, $seen), $user));
    }

    public function hold(OutboxMessage $message, User $user, ?string $reason): OutboxMessage
    {
        return DB::transaction(function () use ($message, $user, $reason) {
            $message = $this->lock($message);
            $this->authorize($user, $message, 'inbox.outbox.create');
            $this->ensureUnsent($message);
            $message->approvals()->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_reason' => 'Held.']);
            $message->update(['status' => OutboxStatus::Held, 'held_reason' => $reason ?: "Held by {$user->name}"]);
            $this->activity->log(ActivityEvent::OutboxHeld, $message->workspace, $user, $message, ['subject' => $message->subject]);

            return $message;
        });
    }

    /** The gate. Every check is repeated here whoever or whatever calls it. */
    public function send(OutboxMessage $message, ?User $actor = null): OutboxMessage
    {
        return DB::transaction(function () use ($message, $actor) {
            $message = $this->lock($message);
            $this->ensureUnsent($message);
            $leader = $this->leaders->for($message->client);
            $approval = $message->approvals()->whereNull('revoked_at')->latest('id')->first();
            $valid = $leader && $approval && $approval->approved_by === $leader->id
                && hash_equals($approval->content_hash, $this->hash($message))
                && $message->status === OutboxStatus::Approved
                && $leader->hasPermission('inbox.outbox.approve', $message->workspace_id);
            if (! $valid) {
                throw ValidationException::withMessages(['approval' => $leader
                    ? 'This email needs an approval from the client\'s team leader for its current text.'
                    : 'This email is on hold. '.$this->leaders->problem($message->client)]);
            }

            $this->ensureComplete($message);
            $this->ensureWanted($message);

            $message->update(['status' => OutboxStatus::Sent, 'sent_at' => now()]);
            // Inside the transaction and last: if sending fails, the email is not marked as sent.
            $message->update(['delivery' => $this->deliver($message)]);
            if ($message->source === 'follow_up') {
                LeadService::recordClientEmail($message->client, $message->subject."\n\n".$message->body, $message->delivery, $message->created_by);
            }
            $message->inboxMessage()->update(['status' => 'replied']);
            // A request from the portal: whoever asked finds the answer there as well.
            if ($message->source === 'reply' && $message->inboxMessage?->channel === MessageChannel::Portal) {
                $this->notifier->send($message->workspace_id, [$message->inboxMessage->created_by], 'request.answered', 'Your request was answered.', 'requests', (string) $message->id);
            }
            $this->activity->log(ActivityEvent::OutboxSent, $message->workspace, $actor, $message, ['subject' => $message->subject, 'delivery' => $message->delivery]);

            return $message;
        });
    }

    private function deliver(OutboxMessage $message): string
    {
        $answers = $message->inboxMessage;
        if ($message->channel === MessageChannel::Whatsapp->value) {
            // Resolved here: WhatsApp also fills the inbox, which drafts through this class.
            return app(WhatsAppService::class)->send($message->workspace_id, $message->to, $message->body, $answers, $this->attachments($message));
        }

        [$body, $url] = in_array($message->source, self::COMMERCIAL, true) ? CommercialEmail::sign($message->workspace_id, $message->to, $message->body) : [$message->body, null];

        return $this->mail->send($message->to, $message->subject, $body, $this->attachments($message), unsubscribeUrl: $url, workspaceId: $message->workspace_id, answers: $answers);
    }

    /** What an approval covers. */
    public function hash(OutboxMessage $message): string
    {
        $documents = $message->document_ids ?? [];
        sort($documents);

        return hash('sha256', json_encode([$message->client_id, mb_strtolower(trim($message->to)), $message->subject, $message->body, $documents, ...$message->channel && $message->channel !== MessageChannel::Email->value ? [$message->channel] : []], JSON_THROW_ON_ERROR));
    }

    public function canApprove(User $user, OutboxMessage $message): bool
    {
        return $message->status !== OutboxStatus::Sent && $message->client->team_leader_id === $user->id && $user->hasPermission('inbox.outbox.approve', $message->workspace_id) && $this->leaders->for($message->client) !== null;
    }

    private function visible(Workspace $workspace, User $user): Builder
    {
        abort_unless($user->hasPermission('inbox.outbox.view', $workspace), 403);

        return OutboxMessage::query()->whereBelongsTo($workspace)
            ->whereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id'));
    }

    private function authorize(User $user, OutboxMessage $message, string $permission): void
    {
        abort_unless($user->hasPermission($permission, $message->workspace_id)
            && ($user->isSuperAdmin() || $user->canAccessClient($message->client_id, $message->workspace_id)), 403);
    }

    private function initialStatus(Client $client): array
    {
        return $this->leaders->for($client)
            ? ['status' => OutboxStatus::Waiting, 'held_reason' => null]
            : ['status' => OutboxStatus::Held, 'held_reason' => self::NO_LEADER];
    }

    /** What was approved is what leaves: a file that is gone stops the email instead of being left out. */
    private function ensureComplete(OutboxMessage $message): void
    {
        $ids = $message->document_ids ?? [];
        if ($ids && ClientDocument::query()->where('client_id', $message->client_id)->whereKey($ids)->whereNotNull('storage_path')->count() !== count($ids)) {
            throw ValidationException::withMessages(['document_ids' => 'An attached file no longer exists. Edit the email and approve it again.']);
        }
    }

    /** Asking a former client back, or for a review, is commercial. Answers and reports about their work are not. */
    private function ensureWanted(OutboxMessage $message): void
    {
        if (in_array($message->source, self::COMMERCIAL, true) && ($problem = CommercialEmail::problem($message->workspace_id, $message->to))) {
            throw ValidationException::withMessages(['to' => $problem]);
        }
    }

    private function ensureUnsent(OutboxMessage $message): void
    {
        if ($message->status === OutboxStatus::Sent) {
            throw ValidationException::withMessages(['status' => 'This email has already been sent.']);
        }
    }

    private function lock(OutboxMessage $message): OutboxMessage
    {
        return OutboxMessage::query()->with(['client', 'workspace'])->lockForUpdate()->findOrFail($message->id);
    }

    /** Attachments must be documents of the same client. */
    private function documentIds(Client $client, array $ids, ?string $channel = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $found = $ids ? ClientDocument::query()->whereBelongsTo($client)->whereKey($ids)->get(['id', 'title', 'storage_path', 'original_name', 'size_bytes']) : collect();
        if ($found->count() !== count($ids)) {
            throw ValidationException::withMessages(['document_ids' => 'Attach documents of this client only.']);
        }
        if ($link = $found->firstWhere('storage_path', null)) {
            throw ValidationException::withMessages(['document_ids' => "\"{$link->title}\" is a link, not a file. Put its address in the email instead."]);
        }
        foreach ($channel === MessageChannel::Whatsapp->value ? $found : [] as $document) {
            if ($problem = WhatsAppMedia::problem($document->original_name ?: $document->title, (int) $document->size_bytes)) {
                throw ValidationException::withMessages(['document_ids' => $problem]);
            }
        }

        return $ids;
    }

    private function attachments(OutboxMessage $message): array
    {
        if (! OutboundMail::isLive() || ! $message->document_ids) {
            return [];
        }

        $documents = ClientDocument::query()->where('client_id', $message->client_id)->whereKey($message->document_ids)->whereNotNull('storage_path')->get();

        return $documents->map(fn (ClientDocument $document) => ['name' => $document->original_name ?: $document->title, 'content' => $this->storage->disk($document->storage_disk)->get($document->storage_path), 'mime' => $document->mime_type])->all();
    }
}
