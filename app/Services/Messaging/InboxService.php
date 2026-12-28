<?php

namespace App\Services\Messaging;

use App\Enums\ActivityEvent;
use App\Enums\ArticleStage;
use App\Enums\InboxCategory;
use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Enums\UserRole;
use App\Jobs\Messaging\TriageMessage;
use App\Models\Article;
use App\Models\Client;
use App\Models\InboxMessage;
use App\Models\Lead;
use App\Models\MessageDecision;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\TeamLeaderService;
use App\Services\Delivery\DeliveryWorkflowService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Sales\LeadService;
use App\Services\Sales\OutreachService;
use App\Support\Pagination;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Incoming messages from every channel. Triage labels and routes a message;
 * when it is not sure, a person confirms the category before anything is
 * created from it. Approvals and revisions are suggested, never applied: a
 * piece changes only when a person decides, through the delivery workflow.
 */
class InboxService
{
    private const UNDECIDED = '. Waiting for a decision';

    private const SURE = 70;

    public function __construct(
        private AiService $ai,
        private PortalNotifier $notifier,
        private ActivityLogger $activity,
        private OutboxService $outbox,
        private LeadService $leads, private TeamLeaderService $leaders, private MessageFileService $files,
        private MessageAdvisor $advisor, private DeliveryWorkflowService $workflow, private MessageSettings $settings) {}

    /** @param array{channel: string, from_name: string, body: string, from_address?: ?string, external_id?: ?string, client_id?: ?int, lead_id?: ?int, article_id?: ?int} $data
     * @param  list<UploadedFile>  $files */
    public function receive(Workspace $workspace, array $data, ?User $actor = null, array $files = []): InboxMessage
    {
        // The sender is matched against every client and lead, not only those the person can open.
        return DatabaseContext::forWorkspace($workspace, function () use ($workspace, $data, $actor, $files) {
            $address = filled($data['from_address'] ?? null) ? mb_strtolower(trim($data['from_address'])) : null;
            $client = $this->clientFor($workspace, $data['client_id'] ?? null, $address);
            $lead = $client ? null : $this->leadFor($workspace, $data['lead_id'] ?? null, $address);
            if (! $client && ! $lead && filled($data['thread_id'] ?? null)) {
                // A colleague who answers in a known conversation belongs to the same client or lead.
                $earlier = InboxMessage::query()->whereBelongsTo($workspace)->where('thread_id', $data['thread_id'])->where(fn ($q) => $q->whereNotNull('client_id')->orWhereNotNull('lead_id'))->latest('id')->first();
                $client = $earlier?->client;
                $lead = $client ? null : $earlier?->lead ?? Lead::query()->whereBelongsTo($workspace)->where('thread_id', $data['thread_id'])->first();
            }

            $attributes = [
                'from_name' => $data['from_name'], 'from_address' => $address, 'body' => $data['body'], 'client_id' => $client?->id, 'lead_id' => $lead?->id, ...Arr::only($data, ['thread_id', 'mail_id', 'subject', 'media']),
                'article_id' => $client && ! empty($data['article_id']) ? $client->articles()->whereKey($data['article_id'])->value('id') : null,
                'received_at' => now(), 'created_by' => $actor?->id,
            ];
            $key = ['workspace_id' => $workspace->id, 'channel' => MessageChannel::from($data['channel']), 'external_id' => $data['external_id'] ?? null];
            // The provider's message ID makes repeated webhooks and polls harmless.
            $message = $this->files->saveWith($files, fn () => $key['external_id'] ? InboxMessage::query()->createOrFirst($key, $attributes) : InboxMessage::query()->create([...$key, ...$attributes]));

            if ($message->wasRecentlyCreated) {
                $this->activity->log(ActivityEvent::InboxReceived, $workspace, $actor, $message, ['channel' => $message->channel->value], $actor ? 'portal' : 'system');
                TriageMessage::dispatch($message->workspace_id, $message->id);
            }

            return $message;

        });
    }

    public function triage(InboxMessage $message): void
    {
        if ($message->category) {
            return;
        }

        $result = TriageRules::classify($message->body, $message->lead_id !== null);
        $source = 'rules';
        $draft = $tone = null;
        $advice = [];
        $pieces = $this->advisor->pieces($message)->take(20)->values();

        if ($this->ai->isAvailable()) {
            try {
                $answer = $this->ai->json('inbox.triage', [
                    'sender' => $message->from_name, 'channel' => $message->channel->label(), 'body' => $message->body,
                    'relationship' => $message->client_id ? 'client' : ($message->lead_id ? 'lead' : 'unknown sender'),
                    'pieces' => $pieces->map(fn ($piece, $index) => ($index + 1).". {$piece->title} ({$piece->stage->clientLabel()})")->implode("\n") ?: 'none',
                ], [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['category', 'confidence', 'reply', 'tone', 'action', 'piece', 'reason'],
                    'properties' => [
                        'category' => ['type' => 'string', 'enum' => array_column(InboxCategory::cases(), 'value')],
                        'confidence' => ['type' => 'integer'], 'reply' => ['type' => 'string'],
                        'tone' => ['type' => 'integer', 'description' => 'How the sender sounds, from 0 (very unhappy) through 50 (neutral) to 100 (very happy).'],
                        'action' => ['type' => 'string', 'enum' => ['approve', 'changes', 'clarify', 'none'], 'description' => 'What the client wants for a piece of work. "approve" only for an approval without any condition, exception or question.'],
                        'piece' => ['type' => 'integer', 'description' => 'Number of the piece from the list, or 0 when it is not certain which one is meant.'],
                        'reason' => ['type' => 'string', 'description' => 'One short sentence for a colleague: why this category and action.'],
                    ],
                ], $message->workspace_id, $message->client, job: TriageMessage::class);
                if ($category = InboxCategory::tryFrom((string) ($answer['category'] ?? ''))) {
                    $result = ['category' => $category, 'confidence' => max(0, min(100, (int) $answer['confidence']))];
                    $result = $this->advisor->guard(...$result, body: $message->body);
                    $source = 'ai';
                    $advice = ['action' => $answer['action'] ?? null, 'reason' => $answer['reason'] ?? null, 'piece' => $pieces->get((int) ($answer['piece'] ?? 0) - 1)?->id];
                    $draft = trim((string) $answer['reply']) ?: null;
                    $tone = is_numeric($answer['tone'] ?? null) ? max(0, min(100, (int) $answer['tone'])) : null;
                }
            } catch (ClaudeException) {
                // The run is logged as failed; the rules still give the message an owner.
            }
        }

        $labelled = DB::transaction(function () use ($message, $result, $source, $draft, $tone, $advice) {
            // Claude can take a while. Whoever labelled the message meanwhile, a person or a second run, wins.
            $fresh = InboxMessage::query()->with('client')->lockForUpdate()->find($message->id);
            if (! $fresh || $fresh->category) {
                return null;
            }
            $fresh->fill([
                'category' => $result['category'], 'confidence' => $result['confidence'], 'triage_source' => $source, 'draft_reply' => $draft, 'tone' => $tone,
                'first_category' => $result['category'], 'first_confidence' => $result['confidence'], 'first_source' => $source,
                'needs_review' => $result['confidence'] < self::SURE || (! $fresh->client_id && ! $fresh->lead_id),
            ]);
            $fresh->fill($this->advisor->advise($fresh, $advice))->save();

            return $fresh;
        });
        if ($labelled) {
            $this->route($message->refresh());
        }
    }

    /** A person confirms or corrects the category, which also applies its routing. */
    public function confirm(InboxMessage $message, User $user, InboxCategory $category): InboxMessage
    {
        $this->authorize($user, $message, 'inbox.messages.reply');
        $message->update(['category' => $category, 'confidence' => 100, 'triage_source' => 'person', 'needs_review' => false]);
        $this->suggest($message);
        $this->route($message->refresh(), keepAssignee: true);

        return DatabaseContext::forWorkspace($message->workspace_id, fn () => $message->refresh());
    }

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $query = $this->visible($workspace, $user)
            ->with(['client:id,workspace_id,name,slug,team_leader_id', 'lead:id,company', 'assignee:id,name', 'article:id,title', 'answer'])
            ->when(($filters['status'] ?? '') !== '', fn ($query) => $query->where('status', $filters['status']))
            ->when(InboxCategory::tryFrom((string) ($filters['category'] ?? '')), fn ($query, $category) => $query->where('category', $category))
            ->when($filters['assigned_to'] ?? null, fn ($query, $id) => $query->where('assigned_to', (int) $id))
            ->when(filter_var($filters['to_decide'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $query->where('suggestion_status', 'open'))
            ->when(filter_var($filters['needs_review'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $query->where('needs_review', true))
            ->latest('received_at')->latest('id');

        return Pagination::paginate($query, $filters);
    }

    /**
     * Who has messages in the current list, for the people who oversee every message.
     *
     * @return list<array{value: int, label: string, open: int}>
     */
    public function owners(Workspace $workspace, User $user): array
    {
        if (! $user->roleInWorkspace($workspace)?->canManageWorkspace()) {
            return [];
        }
        $open = $this->visible($workspace, $user)->whereNotNull('assigned_to')->toBase()->selectRaw("assigned_to, count(*) filter (where status in ('open', 'pending')) as open")->groupBy('assigned_to')->pluck('open', 'assigned_to');

        return User::query()->whereIn('id', $open->keys())->orderBy('name')->get(['id', 'name'])->map(fn (User $person) => ['value' => $person->id, 'label' => $person->name, 'open' => (int) $open[$person->id]])->all();
    }

    /** The task made from this message, for a person who may see that task. */
    public function taskFor(InboxMessage $message, User $user): ?Task
    {
        return Task::query()->visibleTo($user, $message->workspace)->where('metadata->inbox_message_id', $message->id)->with('assignee:id,name')->first();
    }

    public function find(Workspace $workspace, User $user, int $id): InboxMessage
    {
        return $this->visible($workspace, $user)->findOrFail($id);
    }

    /** People who may own the message: their role must cover it and they must reach its client. */
    public function assignees(InboxMessage $message): array
    {
        $workspace = $message->workspace;

        return DatabaseContext::forWorkspace($workspace, fn () => User::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('role', UserRole::SuperAdmin)
                ->orWhereHas('memberships', fn ($m) => $m->where('workspace_id', $workspace->id)->where('is_active', true)->whereIn('role', [UserRole::Admin, UserRole::Sales, UserRole::TeamLeader])))
            ->orderBy('name')->get()
            ->filter(fn (User $user) => $user->hasPermission('inbox.messages.view', $workspace) && match ($user->roleInWorkspace($workspace)) {
                UserRole::Sales => ! $message->client_id,
                UserRole::TeamLeader => ! $message->lead_id && (! $message->client_id || $user->canAccessClient($message->client_id, $workspace->id)),
                default => true,
            })->map(fn (User $user) => ['value' => $user->id, 'label' => $user->name])->values()->all());
    }

    public function reassign(InboxMessage $message, User $user, int $assigneeId): InboxMessage
    {
        $this->authorize($user, $message, 'inbox.messages.reassign');
        if (! in_array($assigneeId, array_column($this->assignees($message), 'value'), true)) {
            throw ValidationException::withMessages(['assigned_to' => 'Choose someone who can work on this message.']);
        }
        DatabaseContext::forWorkspace($message->workspace_id, fn () => $message->update(['assigned_to' => $assigneeId, 'routing_note' => "Reassigned by {$user->name}"]));
        $this->activity->log(ActivityEvent::InboxReassigned, $message->workspace, $user, $message, ['assigned_to' => $assigneeId]);
        $this->notifier->send($message->workspace_id, [$assigneeId], 'inbox.assigned', "A message from {$message->from_name} was assigned to you.", 'inbox', "$message->id:$assigneeId:".now()->timestamp);

        return $message;
    }

    /** Replies to clients become outbox drafts. Only replies to leads can leave directly. */
    public function reply(InboxMessage $message, User $user, string $body, array $documentIds = [], array $files = []): InboxMessage
    {
        return DB::transaction(function () use ($message, $user, $body, $documentIds, $files) {
            $message = InboxMessage::query()->with(['client', 'lead', 'workspace'])->lockForUpdate()->findOrFail($message->id);
            $this->authorize($user, $message, 'inbox.messages.reply');
            if ($message->status !== 'open') {
                throw ValidationException::withMessages(['status' => 'This message already has a reply.']);
            }

            if ($message->client) {
                $this->files->withDocuments($message->client, $user, $files, fn (array $uploaded) => $this->outbox->draft($message->client, $user, [
                    'channel' => $message->channel === MessageChannel::Whatsapp && $message->external_id ? MessageChannel::Whatsapp->value : MessageChannel::Email->value,
                    'to' => $message->from_address ?: $message->client->contacts()->whereNotNull('email')->value('email')
                        ?: throw ValidationException::withMessages(['body' => 'There is no address to reply to. Add a contact email to the client first.']),
                    'subject' => $message->subject ? mb_substr('Re: '.preg_replace('/^(re:\s*)+/i', '', $message->subject), 0, 200) : 'Re: your message', 'body' => $body, 'source' => 'reply', 'source_key' => "inbox:$message->id", 'replace' => true,
                    'document_ids' => [...$documentIds, ...$uploaded], 'inbox_message_id' => $message->id,
                ]));
                $message->update(['status' => 'pending', 'draft_reply' => $body]);
            } elseif ($message->lead) {
                if ($this->leads->reply($message->lead, $user, $body, files: $files)->delivery === 'simulated') {
                    // Nobody got an answer, so the message keeps waiting for one.
                    $message->update(['draft_reply' => $body]);

                    return $message;
                }
                $message->update(['status' => 'replied', 'draft_reply' => $body]);
            } else {
                throw ValidationException::withMessages(['body' => 'Link this message to a client or lead before replying.']);
            }
            // A reply to a client is a text for the Team Leader until it has really left.
            $this->activity->log($message->client ? ActivityEvent::InboxReplyDrafted : ActivityEvent::InboxReplied, $message->workspace, $user, $message, ['status' => $message->status]);

            return $message;
        });
    }

    public function close(InboxMessage $message, User $user): InboxMessage
    {
        $this->authorize($user, $message, 'inbox.messages.reply');

        return DB::transaction(function () use ($message, $user) {
            $message = InboxMessage::query()->lockForUpdate()->findOrFail($message->id);
            if ($message->suggestion_status === 'open') {
                $this->record($message, $user, 'dismiss', null, note: 'Closed without a decision.');
            }
            $message->update(['status' => 'closed', 'needs_review' => false]);

            return $message;
        });
    }

    /**
     * The only way a client's message changes a piece: a person names the
     * action and the piece, and the delivery workflow checks both again.
     *
     * @param  array{action: string, article_id?: ?int, stage?: ?string, note?: ?string}  $data
     */
    public function decide(InboxMessage $message, User $user, array $data): InboxMessage
    {
        return DB::transaction(function () use ($message, $user, $data) {
            $message = InboxMessage::query()->with(['client', 'workspace'])->lockForUpdate()->findOrFail($message->id);
            $this->authorize($user, $message, 'inbox.messages.reply');
            $fail = fn (string $field, string $text) => throw ValidationException::withMessages([$field => $text]);
            $note = trim((string) ($data['note'] ?? ''));
            if (! $message->client) {
                $fail('action', 'Link this message to a client first.');
            }
            if ($message->suggestion_status === 'dismissed') {
                $fail('action', 'This suggestion was already dismissed.');
            }

            if ($data['action'] === 'dismiss') {
                if ($message->suggestion_status !== 'open') {
                    $fail('action', 'There is no open suggestion to dismiss.');
                }
                $this->record($message, $user, 'dismiss', null, note: $note);
            } elseif ($data['action'] === 'clarify') {
                if ($note === '') {
                    $fail('note', 'Write the question for the client.');
                }
                $this->reply($message, $user, $note);
                $this->record($message->refresh(), $user, 'clarify', null, note: $note);
            } else {
                $article = empty($data['article_id']) ? null : $message->client->articles()->whereNotNull('stage')->lockForUpdate()->find($data['article_id']);
                if (! $article) {
                    $fail('article_id', 'Choose the piece this message is about.');
                }
                if ($message->decisions()->where('article_id', $article->id)->exists()) {
                    $fail('article_id', 'A decision about this piece was already recorded for this message.');
                }
                // A message is not an approval. Whoever moves the piece speaks for the client, so it is their Team Leader.
                if ($problem = $this->leaders->problem($message->client)) {
                    $fail('action', "$problem An Admin has to choose one before this can be decided.");
                }
                abort_unless($message->client->team_leader_id === $user->id, 403, 'Only the Team Leader responsible for this client can decide this.');
                $from = $article->stage;
                if (! empty($data['stage']) && $data['stage'] !== $from->value) {
                    $fail('article_id', "This piece is now \"{$from->label()}\". Reload before deciding.");
                }
                if ($data['action'] === 'changes' && $note === '') {
                    $fail('note', 'Say what needs to change.');
                }
                $step = $data['action'] === 'approve' ? 'client_approve' : ($from === ArticleStage::ClientReview ? 'client_changes' : 'reopen');
                $origin = "{$message->channel->label()} message #{$message->id} from {$message->from_name}";
                $moved = $this->workflow->act($user, $article, $step, ['note' => $data['action'] === 'approve' ? trim("Approved in $origin. $note") : "$note ($origin)"]);
                $this->record($message, $user, $data['action'], $article, $from, $moved->stage, $note);
            }

            return $message;
        });
    }

    /** Pieces the message could be about, with what this person may do to each. */
    public function choices(InboxMessage $message, User $user): array
    {
        $decided = $message->decisions()->whereNotNull('article_id')->pluck('article_id')->all();
        $steps = [];

        return $this->advisor->pieces($message)->reject(fn (Article $piece) => in_array($piece->id, $decided, true))->map(function (Article $piece) use ($message, $user, &$steps) {
            // What is allowed depends on the stage and the person, not on the piece.
            $allowed = $steps[$piece->stage->value] ??= $message->client->team_leader_id === $user->id ? $this->workflow->actions($user, $piece->setRelation('client', $message->client)) : [];

            return ['id' => $piece->id, 'title' => $piece->title, 'stage' => $piece->stage->value, 'stage_label' => $piece->stage->label(), 'approve' => in_array('client_approve', $allowed, true), 'changes' => (bool) array_intersect(['client_changes', 'reopen'], $allowed)];
        })->values()->all();
    }

    private function record(InboxMessage $message, User $user, string $action, ?Article $article, ?ArticleStage $from = null, ?ArticleStage $to = null, string $note = ''): void
    {
        $decision = MessageDecision::query()->create([
            'workspace_id' => $message->workspace_id, 'inbox_message_id' => $message->id, 'article_id' => $article?->id,
            'category' => $message->first_category ?? $message->category, 'confidence' => $message->first_confidence ?? $message->confidence, 'classified_by' => $message->first_source ?? $message->triage_source,
            'suggested_action' => $message->suggested_action, 'suggested_article_id' => $message->suggested_article_id, 'action' => $action,
            'outcome' => match (true) {
                $action === 'dismiss' => 'dismissed',
                $action === 'clarify' => 'clarification',
                $action === $message->suggested_action && in_array($message->suggested_article_id, [null, $article?->id], true) => 'confirmed',
                default => 'modified',
            },
            'from_stage' => $from, 'to_stage' => $to, 'note' => $note ?: null, 'decided_by' => $user->id, 'decided_at' => now(),
        ]);
        $message->update(['suggestion_status' => $action === 'dismiss' ? 'dismissed' : 'decided', 'needs_review' => false, 'routing_note' => str_replace(self::UNDECIDED, '', (string) $message->routing_note) ?: null]);
        $this->activity->log(ActivityEvent::InboxDecided, $message->workspace, $user, $message, [
            'action' => $action, 'outcome' => $decision->outcome, 'suggested' => $message->suggested_action, 'article_id' => $article?->id, 'from' => $from?->value, 'to' => $to?->value,
        ]);
    }

    /** A new category or client changes what can be suggested, until somebody has decided. */
    private function suggest(InboxMessage $message): void
    {
        if (! in_array($message->suggestion_status, ['decided', 'dismissed'], true)) {
            $message->update($this->advisor->advise($message));
        }
    }

    /** Linking an unknown sender gives the message an owner. */
    public function link(InboxMessage $message, User $user, ?int $clientId): InboxMessage
    {
        $this->authorize($user, $message, 'inbox.messages.reply');
        $client = Client::query()->visibleTo($user, $message->workspace)->findOrFail($clientId);
        $message->update(['client_id' => $client->id, 'lead_id' => null]);
        $this->suggest($message->refresh());
        $this->route($message->refresh());

        return DatabaseContext::forWorkspace($message->workspace_id, fn () => $message->refresh());
    }

    private function route(InboxMessage $message, bool $keepAssignee = false): void
    {
        // Routing hands the message to someone else, whose rows the person may not see.
        DatabaseContext::forWorkspace($message->workspace_id, function () use ($message, $keepAssignee) {
            $workspaceId = $message->workspace_id;
            $managers = $this->notifier->managers($workspaceId);
            $admin = $this->notifier->members($workspaceId, UserRole::Admin)->first() ?? $managers->first();
            $sure = ! $message->needs_review;
            $client = $message->client;

            if ($message->lead) {
                $lead = $message->lead;
                $owner = $lead->owner_id ?? $this->notifier->members($workspaceId, UserRole::Sales)->first() ?? $admin;
                // By message, so the same words twice are two lines and routing again adds none.
                $lead->messages()->createOrFirst(['inbox_message_id' => $message->id], ['workspace_id' => $workspaceId, 'direction' => 'in', 'channel' => $message->channel->value, 'body' => $message->body, 'delivery' => 'received']);
                $this->leads->move($lead, [LeadStatus::Queued, LeadStatus::ProposalReady, LeadStatus::Sent, LeadStatus::Opened], LeadStatus::Replied);
                $lead->update(['last_contact_at' => now()]);
                // A person has answered, so no further automatic step goes out.
                OutreachService::stop($lead, 'The lead replied.');
                [$owner, $note, $event, $text] = [$owner, 'Leads go to sales', 'lead.replied', "{$lead->company} replied."];
            } elseif ($message->category === InboxCategory::Billing) {
                $billing = $this->settings->billingOwner($message->workspace);
                [$owner, $note, $event, $text] = [$billing->id ?? $admin, $billing ? "Billing goes to {$billing->name}" : 'Billing goes to an Admin', 'inbox.assigned', "Billing message from {$message->from_name}."];
            } elseif ($client && ($leader = $this->leaders->for($client))) {
                [$owner, $note, $event, $text] = [$leader->id, "Team leader for {$client->name}", 'inbox.assigned', "New message from {$message->from_name}."];
            } else {
                [$owner, $note, $event, $text] = [$admin, $client ? $this->leaders->problem($client) : 'Unknown sender', 'inbox.assigned', "A message from {$message->from_name} needs an owner."];
            }

            if ($client && $sure) {
                $note .= match ($message->category) {
                    InboxCategory::NewRequest => $this->createTask($message, $client, $keepAssignee && $message->assigned_to ? $message->assigned_to : $owner) ? '. Task created' : '',
                    default => '',
                };
            }
            $note .= $message->suggestion_status === 'open' ? self::UNDECIDED : '';
            $message->update(['assigned_to' => $keepAssignee && $message->assigned_to ? $message->assigned_to : $owner, 'routing_note' => $note]);
            $this->notifier->send($workspaceId, [$message->assigned_to], $event, $text, 'inbox', (string) $message->id);
            if ($message->category === InboxCategory::Complaint) {
                $this->notifier->send($workspaceId, $managers, 'inbox.complaint', "Complaint from {$message->from_name}.", 'inbox', (string) $message->id);
            }

        });
    }

    /** The task has no date yet, so its owner is asked for one. Without a Team Leader that is the person who got the message. */
    private function createTask(InboxMessage $message, Client $client, ?int $messageOwner): bool
    {
        if (Task::query()->where('workspace_id', $client->workspace_id)->where('metadata->inbox_message_id', $message->id)->exists()) {
            return true;
        }
        $task = Task::query()->create([
            'workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'assigned_to' => $this->leaders->for($client)?->id, 'title' => 'Client request: '.mb_substr($message->body, 0, 120),
            'description' => $message->body, 'status' => 'backlog', 'priority' => 'normal', 'source' => 'inbox', 'task_type' => 'Request', 'metadata' => ['inbox_message_id' => $message->id],
        ]);
        $this->notifier->send($client->workspace_id, [$task->assigned_to ?? $messageOwner], 'task.needs_date', "A message from {$message->from_name} became a task for {$client->name}. Set a due date.", "tasks?task=$task->id", (string) $task->id);

        return true;
    }

    private function visible(Workspace $workspace, User $user): Builder
    {
        abort_unless($user->hasPermission('inbox.messages.view', $workspace), 403);

        return InboxMessage::query()->visibleTo($user, $workspace);
    }

    private function authorize(User $user, InboxMessage $message, string $permission): void
    {
        abort_unless($user->hasPermission($permission, $message->workspace_id)
            && $this->visible($message->workspace, $user)->whereKey($message->id)->exists(), 403);
    }

    private function clientFor(Workspace $workspace, ?int $id, ?string $address): ?Client
    {
        if ($id) {
            return Client::query()->whereBelongsTo($workspace)->findOrFail($id);
        }

        return $address ? Client::query()->whereBelongsTo($workspace)->whereHas('contacts', fn ($q) => $q->whereRaw('lower(email) = ?', [$address]))->first() : null;
    }

    private function leadFor(Workspace $workspace, ?int $id, ?string $address): ?Lead
    {
        if ($id) {
            return Lead::query()->whereBelongsTo($workspace)->findOrFail($id);
        }

        return $address ? Lead::query()->whereBelongsTo($workspace)->whereRaw('lower(email) = ?', [$address])->latest('id')->first() : null;
    }
}
