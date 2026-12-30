<?php

namespace App\Http\Controllers\Api\Features;

use App\Enums\InboxCategory;
use App\Enums\MessageChannel;
use App\Enums\OutboxStatus;
use App\Jobs\Connectors\FetchMessageMedia;
use App\Models\ClientDocument;
use App\Models\InboxMessage;
use App\Models\MessageDecision;
use App\Models\OutboxMessage;
use App\Services\Clients\ClientReleaseService;
use App\Services\Clients\TeamLeaderService;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\MessageFileService;
use App\Services\Messaging\MessageSettings;
use App\Services\Messaging\OutboundMail;
use App\Services\Messaging\OutboxService;
use App\Services\Money\ReminderRules;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class InboxController extends FeatureController
{
    public function __construct(private InboxService $inbox, private OutboxService $outbox, private TeamLeaderService $leaders, private MessageFileService $files, private ClientReleaseService $releases, private MessageSettings $settings) {}

    public function index(Request $request): JsonResponse
    {
        return $this->page($this->inbox->list($this->workspace(), $request->user(), $request->query()), $this->message(...));
    }

    /** Everyone who has messages, with how many are still open. Only for people who see them all. */
    public function owners(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('inbox.messages.view', $this->workspace()), 403);

        return $this->data($this->inbox->owners($this->workspace(), $request->user()));
    }

    public function settings(Request $request): JsonResponse
    {
        return $this->data($this->settings->show($this->workspace(), $request->user()));
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $this->authorize('updateSettings', $this->workspace());
        $data = $request->validate(['billing_owner_id' => ['present', 'nullable', 'integer'], 'google_review_url' => ['present', 'nullable', 'url:https', 'max:500']]);
        $this->settings->save($this->workspace(), $request->user(), $data);

        return $this->settings($request);
    }

    /** Reads the file of a WhatsApp message again after a problem. */
    public function media(Request $request, string $workspace, int $message): JsonResponse
    {
        $found = $this->find($request, $message);
        abort_unless($request->user()->hasPermission('inbox.messages.reply', $this->workspace()), 403);
        abort_unless($found->media && $found->media['status'] !== 'stored', 422, 'There is no file to read again.');
        $found->update(['media' => [...$found->media, 'status' => 'waiting', 'error' => null]]);
        FetchMessageMedia::dispatch($found->workspace_id, $found->id);

        return $this->detail($found->refresh());
    }

    public function show(Request $request, string $workspace, int $message): JsonResponse
    {
        return $this->detail($this->find($request, $message));
    }

    /** Records a message that arrived outside the connected channels. */
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('inbox.messages.create', $this->workspace()), 403);
        $data = $request->validate([
            'channel' => ['required', Rule::enum(MessageChannel::class)], 'from_name' => ['required', 'string', 'max:200'], 'from_address' => ['nullable', 'email', 'max:255'], 'body' => ['required', 'string', 'max:20000'], 'client_id' => ['nullable', 'integer'], ...MessageFileService::rules(),
        ]);
        if (! empty($data['client_id'])) {
            $this->openClient((int) $data['client_id']);
        }

        return $this->data(['id' => $this->inbox->receive($this->workspace(), $data, $request->user(), $request->file('files', []))->id], 201);
    }

    public function confirm(Request $request, string $workspace, int $message): JsonResponse
    {
        $category = InboxCategory::from($request->validate(['category' => ['required', Rule::enum(InboxCategory::class)]])['category']);

        return $this->after($request, $this->inbox->confirm($this->find($request, $message), $request->user(), $category));
    }

    /** The Team Leader's answer to a suggestion. Nothing about a piece changes before this. */
    public function decide(Request $request, string $workspace, int $message): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'changes', 'clarify', 'dismiss', 'task'])], 'article_id' => ['nullable', 'integer'],
            'stage' => ['nullable', 'string', 'max:30'], 'note' => ['nullable', 'string', 'max:5000'],
            'title' => ['required_if:action,task', 'nullable', 'string', 'max:255'], 'assigned_to' => ['nullable', 'integer'], 'due_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $this->after($request, $this->inbox->decide($this->find($request, $message), $request->user(), $data));
    }

    public function reassign(Request $request, string $workspace, int $message): JsonResponse
    {
        return $this->after($request, $this->inbox->reassign($this->find($request, $message), $request->user(), (int) $request->validate(['assigned_to' => ['required', 'integer']])['assigned_to']));
    }

    public function reply(Request $request, string $workspace, int $message): JsonResponse
    {
        $found = $this->find($request, $message);
        $data = $request->validate(['body' => ['required', 'string', 'max:20000'], 'document_ids' => ['array', 'max:10'], 'document_ids.*' => ['integer'], ...MessageFileService::rules($found->channel === MessageChannel::Whatsapp)]);

        return $this->after($request, $this->inbox->reply($found, $request->user(), $data['body'], $data['document_ids'] ?? [], $request->file('files', [])));
    }

    public function close(Request $request, string $workspace, int $message): JsonResponse
    {
        return $this->after($request, $this->inbox->close($this->find($request, $message), $request->user()));
    }

    public function link(Request $request, string $workspace, int $message): JsonResponse
    {
        return $this->after($request, $this->inbox->link($this->find($request, $message), $request->user(), (int) $request->validate(['client_id' => ['required', 'integer']])['client_id']));
    }

    public function outbox(Request $request): JsonResponse
    {
        return $this->page($this->outbox->list($this->workspace(), $request->user(), $request->query()), $this->email(...));
    }

    public function compose(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('inbox.outbox.create', $this->workspace()), 403);
        $data = $request->validate(['client_id' => ['required', 'integer'], ...$this->emailRules('required')]);
        $client = $this->openClient((int) $data['client_id']);

        return $this->data($this->email($this->files->withDocuments($client, $request->user(), $request->file('files', []), fn (array $uploaded) => $this->outbox->draft($client, $request->user(), [...$data, 'document_ids' => [...$data['document_ids'] ?? [], ...$uploaded], 'source' => 'manual'])->refresh())), 201);
    }

    public function editEmail(Request $request, string $workspace, int $email): JsonResponse
    {
        $message = $this->findEmail($request, $email);
        $rules = $this->emailRules('sometimes');
        if ($message->channel === MessageChannel::Whatsapp->value) {
            // Its number and subject are fixed; the form sends them along.
            unset($rules['to'], $rules['subject']);
            $rules = [...$rules, ...MessageFileService::rules(audio: true)];
        }
        $data = $request->validate($rules);
        if (! empty($data['no_documents'])) {
            // A form cannot send an empty list.
            $data['document_ids'] = [];
        }
        if ($files = $request->file('files', [])) {
            return $this->data($this->email($this->files->withDocuments($message->client, $request->user(), $files, fn (array $uploaded) => $this->outbox->edit($message, $request->user(), [...$data, 'document_ids' => [...$data['document_ids'] ?? $message->document_ids ?? [], ...$uploaded]]))));
        }

        return $this->data($this->email($this->outbox->edit($message, $request->user(), $data)));
    }

    public function approve(Request $request, string $workspace, int $email): JsonResponse
    {
        $data = $request->validate(['send' => ['boolean'], 'content_hash' => ['required_if_accepted:send', 'string', 'size:64']]);
        $message = $this->findEmail($request, $email);

        return $this->data($this->email(empty($data['send'])
            ? $this->outbox->approve($message, $request->user(), $data['content_hash'] ?? null)
            : $this->outbox->approveAndSend($message, $request->user(), $data['content_hash'])));
    }

    /** The first approval of a reminder, by a Super Admin. */
    public function approveFirst(Request $request, string $workspace, int $email): JsonResponse
    {
        $data = $request->validate(['content_hash' => ['required', 'string', 'size:64']]);

        return $this->data($this->email($this->outbox->approveFirst($this->findEmail($request, $email), $request->user(), $data['content_hash'])));
    }

    public function hold(Request $request, string $workspace, int $email): JsonResponse
    {
        return $this->data($this->email($this->outbox->hold($this->findEmail($request, $email), $request->user(), $request->validate(['reason' => ['nullable', 'string', 'max:300']])['reason'] ?? null)));
    }

    public function send(Request $request, string $workspace, int $email): JsonResponse
    {
        abort_unless($request->user()->hasPermission('inbox.outbox.create', $this->workspace()), 403);

        return $this->data($this->email($this->outbox->send($this->findEmail($request, $email), $request->user())));
    }

    /** Surveys, documents, tasks and content plans that wait for a Team Leader before the client sees them. */
    public function releases(Request $request): JsonResponse
    {
        return $this->data($this->releases->waiting($this->workspace(), $request->user()));
    }

    public function decideRelease(Request $request, string $workspace, int $release): JsonResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:1000'], 'content_hash' => ['nullable', 'string', 'size:64']]);

        return $this->data($this->releases->decide($this->workspace(), $request->user(), $release, (bool) $data['approve'], $data['note'] ?? null, $data['content_hash'] ?? null)->only(['id', 'status']));
    }

    /** A file that came with a message; whoever may read the message may download it. */
    public function file(Request $request, string $workspace, int $file): Response
    {
        return $this->files->download($this->workspace(), $request->user(), $file, $this->inbox);
    }

    private function emailRules(string $presence): array
    {
        return ['to' => [$presence, 'email', 'max:255'], 'subject' => [$presence, 'string', 'max:200'], 'body' => [$presence, 'string', 'max:20000'], 'document_ids' => ['array', 'max:10'], 'document_ids.*' => ['integer'], 'no_documents' => ['boolean'], ...MessageFileService::rules()];
    }

    private function find(Request $request, int $id): InboxMessage
    {
        return $this->inbox->find($this->workspace(), $request->user(), $id);
    }

    private function findEmail(Request $request, int $id): OutboxMessage
    {
        return $this->outbox->find($this->workspace(), $request->user(), $id);
    }

    /** After a reassignment the message may belong to someone else, so it is only returned if still visible. */
    private function after(Request $request, InboxMessage $message): JsonResponse
    {
        try {
            return $this->detail($this->find($request, $message->id));
        } catch (ModelNotFoundException) {
            return $this->data(null);
        }
    }

    private function detail(InboxMessage $message): JsonResponse
    {
        $user = request()->user();
        $workspace = $this->workspace();

        return $this->data([
            ...$this->message($message), 'body' => $message->body, 'draft_reply' => $message->draft_reply, 'media' => $message->media ? Arr::only($message->media, ['type', 'status', 'error']) : null, 'files' => MessageFileService::present($message->files, $workspace),
            'assignees' => $user->hasPermission('inbox.messages.reassign', $workspace) ? $this->inbox->assignees($message) : [],
            'documents' => $message->client_id && $user->hasPermission('operations.documents.view', $workspace) ? ClientDocument::query()->where('client_id', $message->client_id)->whereNotNull('storage_path')->latest('id')->limit(100)->get(['id', 'title'])->map(fn ($document) => ['value' => $document->id, 'label' => $document->title]) : [],
            'suggestion' => $this->suggestion($message),
            'task' => ($task = $this->inbox->taskFor($message, $user)) ? ['id' => $task->id, 'title' => $task->title, 'owner' => $task->assignee?->name, 'due_date' => $task->due_date?->toDateString(), 'needs_date' => $task->needsDate()] : null,
            'live' => OutboundMail::isLive(),
            'can' => ['reply' => $message->status === 'open' && $user->hasPermission('inbox.messages.reply', $workspace), 'reassign' => $user->hasPermission('inbox.messages.reassign', $workspace)],
        ]);
    }

    private function suggestion(InboxMessage $message): ?array
    {
        $user = request()->user();
        if (! $message->client || ! $user->hasPermission('delivery.articles.view', $this->workspace())) {
            return null;
        }
        $decisions = $message->decisions()->with(['article:id,title', 'decider:id,name'])->oldest('id')->get();
        if (! $message->suggestion_status && $decisions->isEmpty()) {
            return null;
        }

        return [
            'status' => $message->suggestion_status, 'action' => $message->suggested_action, 'article_id' => $message->suggested_article_id, 'reason' => $message->suggestion_reason,
            'task' => $this->inbox->taskForm($message, $user),
            'pieces' => $message->suggestion_status === 'dismissed' ? [] : $this->inbox->choices($message, $user),
            'decisions' => $decisions->map(fn (MessageDecision $decision) => [
                'id' => $decision->id, 'action' => $decision->action, 'outcome' => $decision->outcome, 'suggested_action' => $decision->suggested_action, 'category' => $decision->category?->label(), 'confidence' => $decision->confidence, 'classified_by' => $decision->classified_by,
                'piece' => $decision->article?->only(['id', 'title']), 'from' => $decision->from_stage?->label(), 'to' => $decision->to_stage?->label(), 'by' => $decision->decider?->name, 'at' => $decision->decided_at->toISOString(), 'note' => $decision->note,
            ]),
            'can' => $user->hasPermission('inbox.messages.reply', $this->workspace()),
        ];
    }

    private function message(InboxMessage $message): array
    {
        return [
            'id' => $message->id, 'from' => $message->from_name, 'from_address' => $message->from_address, 'channel' => $message->channel->label(), 'is_whatsapp' => $message->channel === MessageChannel::Whatsapp, 'is_portal' => $message->channel === MessageChannel::Portal, 'excerpt' => mb_substr($message->body, 0, 160), 'category' => $message->category?->value, 'category_label' => $message->category?->label(),
            'confidence' => $message->confidence, 'triage_source' => $message->triage_source, 'needs_review' => $message->needs_review, 'to_decide' => $message->suggestion_status === 'open', 'routing_note' => $message->routing_note, 'status' => $message->status, 'answer' => match (true) {
                // In the portal the client can read it. Everything else of test mode reached nobody.
                (bool) $message->answer?->portal_at => $message->answer->isSimulated() ? 'portal' : null,
                (bool) $message->answer?->isSimulated() => 'simulated',
                default => null,
            }, 'received_at' => $message->received_at->toISOString(),
            'client' => $message->client?->only(['id', 'name', 'slug']), 'lead' => $message->lead?->only(['id', 'company']), 'assignee' => $message->assignee?->only(['id', 'name']), 'article' => $message->article?->only(['id', 'title']),
        ];
    }

    private function email(OutboxMessage $email): array
    {
        $user = request()->user();
        $email->loadMissing(['client.teamLeader:id,name', 'creator:id,name', 'approvals.approver:id,name', 'ownerApprover:id,name']);
        $approval = $email->currentApproval();
        $status = $email->result();
        $open = ! in_array($email->status, [OutboxStatus::Sent, OutboxStatus::Cancelled], true);
        // A reminder from before amounts were left out.
        $text = fn (string $text) => $email->isReminder() && ! $user->hasPermission('money.invoices.view', $email->workspace_id) ? ReminderRules::withoutAmount($text) : $text;
        $simulated = $status === OutboxStatus::Simulated;
        $problem = $open ? $this->leaders->problem($email->client) : null;
        $write = $user->hasPermission('inbox.outbox.create', $email->workspace_id);

        return [
            'id' => $email->id, 'live' => OutboundMail::isLive(), 'channel' => $email->channel, 'client' => $email->client->only(['id', 'name', 'slug']), 'team_leader' => $problem ? null : $email->client->teamLeader?->name, 'team_leader_problem' => $problem, 'to' => $email->to, 'subject' => $text($email->subject), 'body' => $text($email->body), 'source' => $email->source, 'is_reminder' => $email->isReminder(),
            'first_approval' => $email->isReminder() && ! $email->needsOwner() ? ['by' => $email->ownerApprover?->name, 'at' => $email->owner_approved_at->toISOString()] : null,
            'status' => $status->value, 'status_label' => $status->label(), 'simulated_at' => $email->simulated_at?->toISOString(), 'portal_at' => $email->portal_at?->toISOString(),
            'held_reason' => $email->held_reason ?? ($status === OutboxStatus::Waiting && $email->status === OutboxStatus::Approved ? 'Approved in test mode. It needs a new approval before it really leaves.' : null), 'delivery' => $email->delivery, 'sent_at' => $simulated ? null : $email->sent_at?->toISOString(), 'created_at' => $email->created_at?->toISOString(), 'created_by' => $email->creator?->name ?? 'Automatic', 'attachments' => $email->document_ids ? ClientDocument::query()->whereKey($email->document_ids)->orderBy('id')->get(['id', 'title', 'original_name'])->map(fn ($document) => ['id' => $document->id, 'name' => $document->original_name ?: $document->title, 'url' => route('workspace.api.documents.download', ['workspace' => $this->workspace()->slug, 'document' => $document->id], false)]) : [],
            'content_hash' => $open ? $this->outbox->hash($email) : null, 'approval' => $approval ? ['by' => $approval->approver?->name, 'at' => $approval->created_at?->toISOString()] : null,
            'can' => ['edit' => $open && $write && ! $email->portal_at, 'approve' => $approve = $this->outbox->canApprove($user, $email) && ! $approval, 'approve_first' => $this->outbox->canApproveFirst($user, $email), 'approve_send' => $approve && $write, 'hold' => $open && $write && ! in_array($status, [OutboxStatus::Held, OutboxStatus::Simulated], true), 'send' => $write && $status === OutboxStatus::Approved],
        ];
    }
}
