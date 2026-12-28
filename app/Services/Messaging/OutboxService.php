<?php

namespace App\Services\Messaging;

use App\Enums\ActivityEvent;
use App\Enums\MessageChannel;
use App\Enums\OutboxStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\Invoice;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Authorization\WorkspacePermissions;
use App\Services\Clients\TeamLeaderService;
use App\Services\Connectors\WhatsAppMedia;
use App\Services\Connectors\WhatsAppService;
use App\Services\Delivery\DeliveryWorkflowService;
use App\Services\Money\ReminderRules;
use App\Services\Notifications\PortalNotifier;
use App\Services\Platform\PortalDefaults;
use App\Services\Sales\CommercialEmail;
use App\Services\Sales\LeadService;
use App\Services\Workspaces\WorkspaceStorageService;
use App\Support\Pagination;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Every email to a client goes through here. Nothing is sent without an
 * approval from the client's own Team Leader that matches the exact recipient,
 * subject, text and attachments. The rule is checked again at the moment of
 * sending, and database triggers refuse to mark an unapproved email as sent.
 *
 * In test mode nothing leaves: an approved message ends as simulated, and its
 * approval is used up. An answer in the client's own portal is real in both
 * modes, so it is recorded apart from the email about it (portal_at).
 *
 * A reminder about an invoice needs a Super Admin first and then the Team
 * Leader, for the same text. It is cancelled once the invoice is paid.
 */
class OutboxService
{
    private const COMMERCIAL = ['follow_up', 'review_request'];

    /** No trace of a simulated send on a message that is on its way again. */
    private const NOT_GONE = ['simulated_at' => null, 'delivery' => null];

    private const NO_OWNER = ['owner_approved_by' => null, 'owner_approved_at' => null, 'owner_approved_hash' => null, 'owner_approved_live' => false];

    public const NO_LEADER = 'This client has no team leader to approve it.';

    public function __construct(private ActivityLogger $activity, private PortalNotifier $notifier, private OutboundMail $mail, private TeamLeaderService $leaders, private WorkspaceStorageService $storage) {}

    /**
     * Any part of the portal may draft; drafting never sends. With a source_key
     * the same automatic email is created only once. With replace, a simulated one takes the new text.
     *
     * @param  array{to: string, subject: string, body: string, source: string, source_key?: ?string, document_ids?: array, article_id?: ?int, inbox_message_id?: ?int, channel?: string, replace?: bool, invoice_id?: ?int, reminder_step?: ?int}  $data
     */
    public function draft(Client $client, ?User $author, array $data): OutboxMessage
    {
        return DB::transaction(function () use ($client, $author, $data) {
            $attributes = [
                'client_id' => $client->id, 'created_by' => $author?->id,
                ...Arr::only($data, ['to', 'subject', 'body', 'source', 'article_id', 'inbox_message_id', 'channel', 'invoice_id', 'reminder_step']),
                'document_ids' => $this->documentIds($client, $data['document_ids'] ?? [], $data['channel'] ?? null),
                ...$this->initialStatus($client),
            ];
            $message = filled($data['source_key'] ?? null)
                ? OutboxMessage::query()->createOrFirst(['workspace_id' => $client->workspace_id, 'source_key' => $data['source_key']], $attributes)
                : OutboxMessage::query()->create(['workspace_id' => $client->workspace_id, ...$attributes]);
            $again = ! $message->wasRecentlyCreated && ($data['replace'] ?? false) && ($message = $this->lock($message))->isSimulated() && ! $message->portal_at;
            if ($again) {
                $this->revoke($message, 'A new text was written.');
                $message->update([...$attributes, ...self::NOT_GONE]);
            }

            if ($message->wasRecentlyCreated || $again) {
                $this->activity->log(ActivityEvent::OutboxDrafted, $client->workspace, $author, $message, ['subject' => $message->subject]);
                if ($message->isReminder()) {
                    $this->notifier->send($client->workspace_id, $this->notifier->owners($client->workspace_id), 'outbox.waiting', "A reminder to {$client->name} is waiting for your approval: {$message->subject}", 'inbox?tab=outbox', (string) $message->id);

                    return $message;
                }
                $leader = $this->leaders->for($client);
                $to = $leader ? [$leader] : $this->notifier->managers($client->workspace_id);
                $text = $leader ? "An email to {$client->name} is waiting for your approval: {$message->subject}" : "An email to {$client->name} is on hold. {$this->leaders->problem($client)} Subject: {$message->subject}";
                $this->notifier->send($client->workspace_id, $to, 'outbox.waiting', $text, 'inbox?tab=outbox', $message->id.($again ? ':'.$message->approvals()->count() : ''));
            }

            return $message;
        });
    }

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $query = $this->visible($workspace, $user)
            ->with(['client:id,workspace_id,name,slug,team_leader_id', 'client.teamLeader:id,name', 'creator:id,name', 'approvals' => fn ($q) => $q->with('approver:id,name')->latest('id')])
            ->when(OutboxStatus::tryFrom((string) ($filters['status'] ?? '')), fn ($query, $status) => match ($status) {
                OutboxStatus::Waiting => $query->toApprove(),
                OutboxStatus::Approved => $query->approved(),
                OutboxStatus::OwnerReview => $query->toApproveFirst(),
                OutboxStatus::Held, OutboxStatus::Cancelled => $query->where('status', $status),
                OutboxStatus::Sent => $query->reallySent(),
                OutboxStatus::Simulated => $query->simulated(),
            })
            ->when(($filters['status'] ?? '') === 'open', fn ($query) => $query->whereNotIn('status', [OutboxStatus::Sent, OutboxStatus::Simulated, OutboxStatus::Cancelled]))
            // What waits for this person: a Team Leader's own clients, or everything for those who watch over it.
            ->when(filter_var($filters['to_approve'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $user->roleInWorkspace($workspace) === UserRole::TeamLeader
                ? $query->toApprove()->whereHas('client', fn ($q) => $q->where('team_leader_id', $user->id))
                : $query->where(fn ($q) => $q->where(fn ($q) => $q->toApprove())->orWhere(fn ($q) => $q->toApproveFirst())))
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
            $this->ensureUnread($message);
            $before = $this->hash($message);
            // A WhatsApp reply only goes to the number that wrote.
            $isEmail = $message->channel !== MessageChannel::Whatsapp->value;
            $message->fill(Arr::only($data, $isEmail ? ['to', 'subject', 'body'] : ['body']));
            if (array_key_exists('document_ids', $data)) {
                $message->document_ids = $this->documentIds($message->client, $data['document_ids'] ?? [], $message->channel);
            }
            if ($message->isReminder()) {
                $this->ensureNoAmount($message, ReminderRules::invoice($message));
            }
            if ($this->hash($message) !== $before) {
                $this->revoke($message, 'The email was edited after approval.');
                $message->fill([...$this->initialStatus($message->client), ...self::NOT_GONE, ...self::NO_OWNER]);
                if ($message->isReminder()) {
                    $this->notifier->send($message->workspace_id, $this->notifier->owners($message->workspace_id)->reject($user->id), 'outbox.waiting', "A reminder to {$message->client->name} was changed and needs your approval: {$message->subject}", 'inbox?tab=outbox', $message->id.':'.now()->getTimestamp());
                }
            }
            $message->save();
            $this->activity->log(ActivityEvent::OutboxEdited, $message->workspace, $user, $message, ['subject' => $message->subject]);

            return $message;
        });
    }

    /** The first of the two approvals of a reminder, for the text on the screen. The Team Leader still decides after it. */
    public function approveFirst(OutboxMessage $message, User $user, string $seen): OutboxMessage
    {
        return DB::transaction(function () use ($message, $user, $seen) {
            $message = $this->lock($message);
            abort_unless($user->isSuperAdmin() && $message->isReminder(), 403, 'Only a Super Admin gives the first approval of a reminder.');
            $this->ensureUnsent($message);
            if ($cancelled = $this->cancelUnwanted($message, $user)) {
                return $cancelled;
            }
            if (! hash_equals($this->hash($message), $seen)) {
                throw ValidationException::withMessages(['content_hash' => 'This message was changed since you opened it. Read it again before you approve it.']);
            }
            $this->ensureNoAmount($message, ReminderRules::invoice($message));
            $this->revoke($message, 'A new first approval was given.');
            $message->update([...$this->initialStatus($message->client), ...self::NOT_GONE, 'owner_approved_by' => $user->id, 'owner_approved_at' => now(), 'owner_approved_hash' => $this->hash($message), 'owner_approved_live' => OutboundMail::isLive()]);
            $this->activity->log(ActivityEvent::OutboxOwnerApproved, $message->workspace, $user, $message, ['subject' => $message->subject]);
            if ($leader = $this->leaders->for($message->client)) {
                $this->notifier->send($message->workspace_id, [$leader], 'outbox.waiting', "An email to {$message->client->name} is waiting for your approval: {$message->subject}", 'inbox?tab=outbox', "$message->id:leader:".now()->getTimestamp());
            }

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
            if ($cancelled = $this->cancelUnwanted($message, $user)) {
                return $cancelled;
            }
            if ($message->needsOwner() || ($message->isReminder() && ! hash_equals((string) $message->owner_approved_hash, $this->hash($message)))) {
                throw ValidationException::withMessages(['approval' => 'A Super Admin has to approve this reminder first.']);
            }
            if ($message->portal_at && ! OutboundMail::isLive()) {
                throw ValidationException::withMessages(['status' => 'The client already has this answer in the portal. Its email can only leave once real sending is on.']);
            }
            if ($seen !== null && ! hash_equals($this->hash($message), $seen)) {
                throw ValidationException::withMessages(['content_hash' => 'This message was changed since you opened it. Read it again before you approve it.']);
            }
            $this->revoke($message, 'Replaced by a new approval.');
            $message->approvals()->create(['workspace_id' => $message->workspace_id, 'approved_by' => $user->id, 'content_hash' => $this->hash($message), 'live' => OutboundMail::isLive()]);
            $message->update(['status' => OutboxStatus::Approved, 'held_reason' => null, ...self::NOT_GONE]);
            $this->activity->log(ActivityEvent::OutboxApproved, $message->workspace, $user, $message, ['subject' => $message->subject]);

            return $message;
        });
    }

    /** One step for the Team Leader, with the same approval and the same gate. If it cannot leave, it is not approved either. */
    public function approveAndSend(OutboxMessage $message, User $user, string $seen): OutboxMessage
    {
        abort_unless($user->hasPermission('inbox.outbox.create', $message->workspace_id), 403);

        return DB::transaction(function () use ($message, $user, $seen) {
            $message = $this->approve($message, $user, $seen);

            return $message->status === OutboxStatus::Cancelled ? $message : $this->send($message, $user);
        });
    }

    public function hold(OutboxMessage $message, User $user, ?string $reason): OutboxMessage
    {
        return DB::transaction(function () use ($message, $user, $reason) {
            $message = $this->lock($message);
            $this->authorize($user, $message, 'inbox.outbox.create');
            $this->ensureUnsent($message);
            if ($message->status === OutboxStatus::Simulated) {
                throw ValidationException::withMessages(['status' => 'This message was only simulated. It cannot leave without a new approval.']);
            }
            $this->revoke($message, 'Held.');
            $message->update(['status' => OutboxStatus::Held, 'held_reason' => $reason ?: "Held by {$user->name}", ...self::NO_OWNER]);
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
            // The invoice stays locked until the reminder has left, so a payment cannot slip in between.
            if ($cancelled = $this->cancelUnwanted($message, $actor)) {
                return $cancelled;
            }
            $leader = $this->leaders->for($message->client);
            $approval = $message->approvals()->whereNull('revoked_at')->latest('id')->first();
            if ($approval && ! $approval->live && OutboundMail::isLive()) {
                throw ValidationException::withMessages(['approval' => 'This was approved in test mode. The client\'s Team Leader has to read and approve it again before it really leaves.']);
            }
            $valid = $leader && $approval && $approval->approved_by === $leader->id
                && hash_equals($approval->content_hash, $this->hash($message))
                && $message->status === OutboxStatus::Approved
                && $leader->hasPermission('inbox.outbox.approve', $message->workspace_id);
            if (! $valid) {
                throw ValidationException::withMessages(['approval' => $leader
                    ? 'This email needs an approval from the client\'s team leader for its current text.'
                    : 'This email is on hold. '.$this->leaders->problem($message->client)]);
            }

            $this->ensureOwnerApproved($message);
            $this->ensureComplete($message);
            $this->ensureWanted($message);

            if (! OutboundMail::isLive()) {
                return $this->simulate($message, $actor);
            }

            $message->update(['status' => OutboxStatus::Sent, 'sent_at' => now(), ...self::NOT_GONE]);
            // Inside the transaction and last: if sending fails, the email is not marked as sent.
            $message->update(['delivery' => $this->deliver($message)]);
            if ($message->delivery === 'simulated') {
                throw new LogicException('A simulated message is never marked as sent.');
            }
            $this->recordFollowUp($message);
            $message->inboxMessage()->update(['status' => 'replied']);
            $this->answerInPortal($message, $actor);
            if ($message->source === 'delivery' && $message->article) {
                // Resolved here: the workflow also writes emails through this class.
                app(DeliveryWorkflowService::class)->emailLeft($message, $actor);
            }
            $this->activity->log(ActivityEvent::OutboxSent, $message->workspace, $actor, $message, ['subject' => $message->subject, 'delivery' => $message->delivery]);

            return $message;
        });
    }

    /** Test mode: nobody receives it. Only an answer in the client's own portal is real. */
    private function simulate(OutboxMessage $message, ?User $actor): OutboxMessage
    {
        $answered = $this->answerInPortal($message, $actor);
        $message->update(['status' => OutboxStatus::Simulated, 'delivery' => 'simulated', 'simulated_at' => now(), 'sent_at' => null, ...self::NO_OWNER]);
        // Used up, so going live never finds an approval that lets it leave.
        $this->revoke($message, 'Used for a simulated message in test mode.');
        $this->recordFollowUp($message);
        // Without an answer the client's message goes back to the ones to answer.
        $message->inboxMessage()->when(! $answered, fn ($query) => $query->where('status', 'pending'))->update(['status' => $answered ? 'replied' : 'open']);
        $this->activity->log(ActivityEvent::OutboxSimulated, $message->workspace, $actor, $message, ['subject' => $message->subject, 'channel' => $message->channel]);

        return $message;
    }

    /**
     * A request from the portal: whoever asked reads the approved answer there. It needs no email, so it is
     * real in test mode as well, as long as the client has an account that can open it.
     */
    private function answerInPortal(OutboxMessage $message, ?User $actor): bool
    {
        $question = $message->inboxMessage;
        if ($message->source !== 'reply' || $question?->channel !== MessageChannel::Portal || ! WorkspacePermissions::granted(UserRole::Client, 'portal.requests.view')) {
            return false;
        }
        $readers = $this->notifier->members($message->workspace_id, UserRole::Client, $message->client);
        if ($readers->isEmpty()) {
            return false;
        }
        if (! $message->portal_at) {
            $message->update(['portal_at' => now()]);
            $this->notifier->send($message->workspace_id, $readers->intersect([$question->created_by]), 'request.answered', 'Your request was answered.', 'requests', (string) $message->id);
            $this->activity->log(ActivityEvent::OutboxAnswered, $message->workspace, $actor, $message, ['subject' => $message->subject]);
        }

        return true;
    }

    private function recordFollowUp(OutboxMessage $message): void
    {
        if ($message->source === 'follow_up') {
            LeadService::recordClientEmail($message->client, $message->subject."\n\n".$message->body, $message->delivery, $message->created_by);
        }
    }

    private function revoke(OutboxMessage $message, string $reason): void
    {
        $message->approvals()->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
        $message->unsetRelation('approvals');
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
        return ! in_array($message->status, [OutboxStatus::Sent, OutboxStatus::Cancelled], true) && ! $message->needsOwner() && (! $message->portal_at || OutboundMail::isLive()) && $message->client->team_leader_id === $user->id && $user->hasPermission('inbox.outbox.approve', $message->workspace_id) && $this->leaders->for($message->client) !== null;
    }

    /** A Super Admin, while the first approval is missing or came from someone who is no longer one. */
    public function canApproveFirst(User $user, OutboxMessage $message): bool
    {
        return $user->isSuperAdmin() && $message->isReminder() && ! in_array($message->status, [OutboxStatus::Sent, OutboxStatus::Cancelled], true) && ($message->needsOwner() || ! $this->ownerIsActive($message));
    }

    /**
     * Stops reminders that have not left, because the invoice was paid or voided or a newer one took over.
     * The caller holds the lock on the invoice and has authorized the change.
     */
    public function cancelReminders(Invoice $invoice, ?User $actor = null, ?OutboxMessage $newer = null): void
    {
        DatabaseContext::forWorkspace($invoice->workspace_id, fn () => OutboxMessage::query()->with(['client', 'workspace'])->where('invoice_id', $invoice->id)->where('source', OutboxMessage::REMINDER)
            ->whereIn('status', [OutboxStatus::Waiting, OutboxStatus::Approved, OutboxStatus::Held])->when($newer, fn ($query) => $query->where('id', '<', $newer->id))->lockForUpdate()->get()
            ->each(fn (OutboxMessage $message) => $this->cancel($message, $newer ? ReminderRules::REPLACED : ReminderRules::stop($message, $invoice), $actor)));
    }

    /** A reminder with an amount, from before that was refused, gets the new text and needs both approvals again. */
    public function rewriteReminder(OutboxMessage $message, string $subject, string $body): void
    {
        $this->revoke($message, 'The amount was taken out.');
        $message->update(['subject' => $subject, 'body' => $body, ...$this->initialStatus($message->client), ...self::NOT_GONE, ...self::NO_OWNER]);
        $this->activity->log(ActivityEvent::OutboxEdited, $message->workspace, null, $message, ['subject' => $subject, 'reason' => 'The amount was taken out.']);
    }

    private function cancelUnwanted(OutboxMessage $message, ?User $actor): ?OutboxMessage
    {
        $reason = $message->isReminder() ? ReminderRules::stop($message, ReminderRules::invoice($message)) : null;

        return $reason ? $this->cancel($message, $reason, $actor) : null;
    }

    private function cancel(OutboxMessage $message, string $reason, ?User $actor): OutboxMessage
    {
        $this->revoke($message, $reason);
        $message->update(['status' => OutboxStatus::Cancelled, 'held_reason' => $reason, ...self::NOT_GONE]);
        $this->activity->log(ActivityEvent::OutboxCancelled, $message->workspace, $actor, $message, ['subject' => $message->subject, 'reason' => $reason]);

        return $message;
    }

    private function ownerIsActive(OutboxMessage $message): bool
    {
        return $message->owner_approved_by !== null && DatabaseContext::forWorkspace($message->workspace_id, fn () => User::query()->whereKey($message->owner_approved_by)->where('is_active', true)->where('role', UserRole::SuperAdmin)->exists());
    }

    private function ensureOwnerApproved(OutboxMessage $message): void
    {
        if ($message->isReminder() && ($message->needsOwner() || ! hash_equals((string) $message->owner_approved_hash, $this->hash($message)) || ! $this->ownerIsActive($message))) {
            throw ValidationException::withMessages(['approval' => 'A Super Admin has to approve this reminder first.']);
        }
    }

    private function ensureNoAmount(OutboxMessage $message, ?Invoice $invoice): void
    {
        if (ReminderRules::mentionsAmount("$message->subject\n$message->body", $invoice)) {
            throw ValidationException::withMessages(['body' => ReminderRules::NO_AMOUNT]);
        }
        if ($message->document_ids) {
            throw ValidationException::withMessages(['document_ids' => 'A reminder has no attachments, because an invoice shows the amount.']);
        }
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
        // A request of test mode does not count, so an old one could follow a real one.
        if ($message->source === 'review_request' && OutboxMessage::query()->where('client_id', $message->client_id)->where('source', 'review_request')->reallySent()->where('sent_at', '>', now()->subMonths(PortalDefaults::get('survey_months')))->exists()) {
            throw ValidationException::withMessages(['to' => 'This client was asked for a review in the last six months.']);
        }
    }

    private function ensureUnsent(OutboxMessage $message): void
    {
        if ($message->status === OutboxStatus::Sent) {
            throw ValidationException::withMessages(['status' => 'This email has already been sent.']);
        }
        if ($message->status === OutboxStatus::Cancelled) {
            throw ValidationException::withMessages(['status' => "This email was cancelled. $message->held_reason"]);
        }
    }

    /** What the client has read in the portal stays what it was. */
    private function ensureUnread(OutboxMessage $message): void
    {
        if ($message->portal_at) {
            throw ValidationException::withMessages(['status' => 'The client already has this answer in the portal, so it cannot be changed.']);
        }
    }

    private function lock(OutboxMessage $message): OutboxMessage
    {
        // The invoice first, in the same order as marking it paid.
        ReminderRules::invoice($message);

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
