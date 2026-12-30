<?php

namespace App\Services\Portal;

use App\Enums\ArticleStage;
use App\Enums\InboxCategory;
use App\Enums\MessageChannel;
use App\Enums\OutboxStatus;
use App\Models\Article;
use App\Models\AskMessage;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ContentCalendarEntry;
use App\Models\InboxMessage;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Delivery\ActionPlanService;
use App\Services\Delivery\DeliveryWorkflowService;
use App\Services\Delivery\PiecePerformance;
use App\Services\Messaging\InboxService;
use App\Services\Reporting\PerformanceService;
use App\Services\Reporting\SurveyService;
use App\Services\Retention\ProviderRetention;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Everything a Client account can see. Results are built field by field from
 * an explicit list; internal resources are never reused here, so a new
 * internal column cannot reach a client by accident.
 */
class ClientPortalService
{
    private const REQUESTS = [InboxCategory::NewRequest, InboxCategory::Revision, InboxCategory::Approval, InboxCategory::ApprovalRevision, InboxCategory::Question];

    public function __construct(
        private ActionPlanService $plans,
        private PerformanceService $performance,
        private DeliveryWorkflowService $workflow,
        private InboxService $inbox,
        private AiService $ai,
        private PiecePerformance $results,
        private PiecePerformance $pieces,
    ) {}

    /** Resolves the client from the account's own grants; the browser's choice is only a selection among them. */
    public function client(Workspace $workspace, User $user, ?int $id, string $permission): Client
    {
        abort_unless($user->hasPermission($permission, $workspace), 403);
        $clients = self::clientsOf($workspace, $user);

        return ($id ? $clients->where('clients.id', $id)->first() : $clients->first()) ?? abort(404);
    }

    public static function clientsOf(Workspace $workspace, User $user): BelongsToMany
    {
        return $user->grantedClients($workspace->id)->where('clients.status', '!=', 'archived')->orderBy('clients.name');
    }

    public function overview(Client $client): array
    {
        $performance = $this->performance->dashboard($client);

        return [
            'client' => ['id' => $client->id, 'name' => $client->name], 'words' => $this->plans->words($client, $this->plans->today($client->workspace)),
            'waiting' => $client->articles()->shownToClient()->where('stage', ArticleStage::ClientReview)->orderBy('due_date')->get(['id', 'title', 'due_date'])->map(fn ($article) => ['id' => $article->id, 'title' => $article->title, 'due' => $article->due_date?->toDateString()]),
            'published' => $client->articles()->shownToClient()->where('stage', ArticleStage::Published)->count(), 'survey_open' => $client->surveys()->whereNull('completed_at')->exists(),
            'performance' => $performance,
        ];
    }

    public function content(Client $client): array
    {
        return $client->articles()->shownToClient()->with($client->show_writer_names ? ['writer:id,name'] : [])->orderByRaw('due_date nulls last')->get()
            ->pipe(function ($articles) use ($client) {
                $results = $this->results->forPieces($articles);

                return $articles->map(fn (Article $article) => [...$this->piece($client, $article), 'results' => isset($results[$article->id]) ? Arr::only($results[$article->id], ['views', 'clicks', 'impressions', 'sessions', 'enquiries', 'conversions', 'best_position', 'keywords', 'months', 'updated_at']) : null]);
            })->concat($this->planned($client))->sortBy(fn (array $row) => $row['due'] ?? '9999')->values()->all();
    }

    /** What is planned, released by the Team Leader and not started yet. Notes and angles stay internal. */
    private function planned(Client $client): Collection
    {
        return $client->calendarEntries()->where('visible_to_client', true)->whereNull('article_id')->whereNotIn('status', ContentCalendarEntry::NOT_PLANNED)->with($client->show_writer_names ? ['writer:id,name'] : [])->get()->map(fn (ContentCalendarEntry $entry) => [
            'id' => "planned-$entry->id", 'title' => $entry->title, 'type' => $entry->content_type->label(), 'due' => ($entry->publish_date ?? $entry->due_date)?->toDateString(), 'status' => 'Planned', 'url' => null, 'published_at' => null, 'keyword' => $entry->target_keyword, 'volume' => null, 'words' => null,
            ...$client->show_writer_names ? ['writer' => $entry->writer?->name] : [], 'can' => ['decide' => false], 'planned' => true, 'results' => null,
        ])->toBase();
    }

    /** The text is readable once it has been sent for review, not while it is being written. */
    public function show(Client $client, int $id): array
    {
        $article = $client->articles()->shownToClient()->findOrFail($id);
        $readable = $article->stage === ArticleStage::ClientReview || $article->stage->isDone();

        return [...$this->piece($client, $article), 'body' => $readable ? $article->content_body : null,
            'comments' => $article->comments()->where('from_client', true)->oldest('id')->get()->map(fn ($comment) => ['body' => $comment->body, 'at' => $comment->created_at?->toISOString()])];
    }

    public function decide(Client $client, User $user, int $id, bool $approve, ?string $note): array
    {
        $article = $client->articles()->shownToClient()->findOrFail($id);
        $this->workflow->act($user, $article, $approve ? 'client_approve' : 'client_changes', ['note' => $note]);

        return $this->show($client, $id);
    }

    public function requests(Client $client): array
    {
        // Read for the workspace, because a client account has no access to the inbox itself. Only this client's rows are asked for.
        return DatabaseContext::forWorkspace($client->workspace_id, function () use ($client) {
            // Messages from other channels show once they are known to be about the work. Billing and complaints stay between the people involved.
            $messages = InboxMessage::query()->whereBelongsTo($client)->where(fn ($query) => $query->where('channel', MessageChannel::Portal)
                ->orWhere(fn ($query) => $query->where('needs_review', false)->whereIn('category', self::REQUESTS)))->latest('id')->limit(50)->get();
            $portal = $messages->where('channel', MessageChannel::Portal)->modelKeys();
            $replies = OutboxMessage::query()->whereBelongsTo($client)->whereIn('inbox_message_id', $messages->modelKeys())->where('source', 'reply')->oldest('id')->get()->keyBy('inbox_message_id');
            // What really reached them: published here, or really sent. Before portal_at existed, a sent answer to a portal request was published too.
            $answers = $replies->filter(fn (OutboxMessage $reply) => $reply->portal_at || ($reply->status === OutboxStatus::Sent && (! $reply->isSimulated() || in_array($reply->inbox_message_id, $portal, true))));

            // Internal routing, categories and drafts are left out.
            return $messages->map(fn (InboxMessage $message) => [
                'id' => $message->id, 'body' => $message->body, 'channel' => $message->channel->label(), 'from' => $message->from_name, 'at' => $message->received_at->toISOString(), 'status' => match (true) {
                    isset($answers[$message->id]), $message->status === 'replied' && ! isset($replies[$message->id]) => 'Answered',
                    $message->status === 'closed' => 'Closed',
                    default => 'Received',
                },
                'answer' => ($answer = $answers[$message->id] ?? null) ? ['body' => $answer->body, 'at' => ($answer->portal_at ?? $answer->sent_at)?->toISOString()] : null,
            ])->all();
        });
    }

    public function request(Client $client, User $user, string $body): void
    {
        $this->inbox->receive($client->workspace, ['channel' => 'portal', 'from_name' => $user->name, 'from_address' => $user->email, 'body' => $body, 'client_id' => $client->id], $user);
    }

    public function reports(Client $client): array
    {
        // A file of the client keeps its own name for them until our title is released.
        return $this->documents($client)->latest('id')->get()->map(fn (ClientDocument $document) => [
            'yours' => (bool) $document->from_client,
            'id' => $document->id, 'title' => $document->visible_to_client ? $document->title : $document->metadata['client_title'] ?? $document->original_name ?? $document->title, 'at' => $document->created_at?->toISOString(), 'uploaded' => $document->storage_path !== null, 'url' => $document->storage_path ? null : $document->external_url,
        ])->all();
    }

    public function report(Client $client, int $id): ClientDocument
    {
        return $this->documents($client)->whereNotNull('storage_path')->findOrFail($id);
    }

    /** What was released to the client, and what they sent themselves. */
    private function documents(Client $client): Builder
    {
        return ClientDocument::query()->whereBelongsTo($client)->where(fn (Builder $query) => $query->where('visible_to_client', true)->orWhere('from_client', true));
    }

    public function survey(Client $client): array
    {
        return ['open' => $client->surveys()->whereNull('completed_at')->exists(), 'questions' => SurveyService::QUESTIONS, 'answers' => SurveyService::ANSWERS];
    }

    public function history(Client $client, User $user): array
    {
        return AskMessage::query()->whereBelongsTo($client)->where('user_id', $user->id)->latest('id')->limit(30)->get()->reverse()->map(fn (AskMessage $message) => $message->only(['id', 'question', 'answer', 'sources']))->values()->all();
    }

    /**
     * Claude receives only the records listed here, all of which the client can
     * already open. Whatever a question or a title says, there is nothing else
     * in the request to reveal.
     */
    public function ask(Client $client, User $user, string $question): array
    {
        $records = $this->records($client);
        $general = [['label' => 'Content plan', 'path' => 'content-plan'], ...$records['keywords'] ? [['label' => 'Keyword positions', 'path' => 'dashboard']] : []];
        $sources = [];
        $by = 'records';
        $answer = null;

        if ($this->ai->isAvailable()) {
            try {
                $given = $this->ai->json('portal.ask', ['records' => json_encode($records, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'question' => $question], [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['answer', 'refs'],
                    'properties' => ['answer' => ['type' => 'string'], 'refs' => ['type' => 'array', 'items' => ['type' => 'string']]],
                ], $client->workspace_id, $client, $user, maxTokens: 1500);
                if ($answer = trim((string) ($given['answer'] ?? '')) ?: null) {
                    $by = 'ai';
                    $sources = $this->sources($records, (array) ($given['refs'] ?? []));
                }
            } catch (ClaudeException) {
                // Falls back to the plain summary below.
            }
        }
        if ($answer === null) {
            [$answer, $refs] = $this->summary($records);
            $sources = [...$general, ...$this->sources($records, $refs)];
        }
        $sources = $sources ?: $general;
        $message = AskMessage::query()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'user_id' => $user->id, 'question' => $question, 'answer' => $answer, 'sources' => $sources, 'answered_by' => $by]);

        return $message->only(['id', 'question', 'answer', 'sources']);
    }

    /** What an answer is based on. Claude reads this, so Semrush figures are only in it with the consent of Semrush. */
    public function records(Client $client): array
    {
        $performance = $this->performance->dashboard($client, forAi: true);
        $articles = fn () => $client->articles()->shownToClient();
        // The newest first, so a long history never pushes out what is happening now.
        $newest = $articles()->with($client->show_writer_names ? ['writer:id,name'] : [])->orderByRaw('coalesce(published_at::date, due_date, created_at::date) desc')->latest('id')->limit(200)->get();
        $figures = $this->pieces->forPieces($newest);

        return [
            'client' => $client->name, 'today' => now()->toDateString(),
            'totals' => $articles()->toBase()->selectRaw('stage, count(*) as pieces')->groupBy('stage')->get()->groupBy(fn ($row) => ArticleStage::from($row->stage)->clientLabel())->map(fn ($rows) => (int) $rows->sum('pieces'))->all(),
            'pieces' => $newest->map(fn (Article $article) => [
                'ref' => "piece-$article->id", ...array_diff_key($this->piece($client, $article), ['id' => 1, 'can' => 1]),
                ...isset($figures[$article->id]) ? ['traffic' => Arr::only($figures[$article->id], ['clicks', 'sessions', 'enquiries', 'last_28_days', ...ProviderRetention::aiMayReadSemrush() ? ['best_position'] : []])] : [],
            ])->values()->all(),
            'reports' => array_map(fn (array $report) => ['ref' => "report-{$report['id']}", 'title' => $report['title'], 'shared' => mb_substr((string) $report['at'], 0, 10)], array_slice(array_values(array_filter($this->reports($client), fn (array $report) => ! $report['yours'])), 0, 30)),
            'keywords' => $performance['keywords']->where('measured', true)->take(100)->map(fn ($row) => array_intersect_key($row, ['keyword' => 1, 'position' => 1, 'change' => 1, 'volume' => 1]))->values()->all(),
            // Keywords competitors rank for and this client does not.
            'missing_keywords' => $performance['gap']['rows']->whereIn('gap', ['missing', 'untapped'])->take(50)->map(fn ($row) => array_intersect_key($row, ['keyword' => 1, 'volume' => 1]))->values()->all(),
        ];
    }

    /** Only records that were in the request become links, whatever the answer names. */
    private function sources(array $records, array $refs): array
    {
        $pieces = array_column($records['pieces'], 'title', 'ref');
        $reports = array_column($records['reports'], 'title', 'ref');
        $links = [];
        foreach (array_unique(array_filter($refs, 'is_string')) as $ref) {
            $link = match (true) {
                isset($pieces[$ref]) => ['label' => $pieces[$ref], 'path' => 'content-plan?piece='.substr($ref, 6)],
                isset($reports[$ref]) => ['label' => $reports[$ref], 'path' => 'client-reports'],
                default => null,
            };
            $links = $link ? [...$links, $link] : $links;
        }

        return array_slice($links, 0, 6);
    }

    /** The plain answer when Claude is not available: what waits, what comes next and what does best. */
    private function summary(array $records): array
    {
        $pieces = collect($records['pieces']);
        $waiting = $pieces->where('status', 'Ready for your review')->take(3);
        $best = $pieces->filter(fn ($piece) => ($piece['traffic']['clicks'] ?? 0) > 0)->sortByDesc('traffic.clicks')->take(3);
        $lines = ['Written answers are not available right now. This is what your account shows: '.array_sum($records['totals']).' pieces, of which '.($records['totals']['Published'] ?? 0).' are published, and '.count($records['keywords']).' tracked keywords.'];
        if ($waiting->isNotEmpty()) {
            $lines[] = 'Waiting for your review: '.$waiting->pluck('title')->implode('; ').'.';
        }
        if ($best->isNotEmpty()) {
            $lines[] = 'Most clicks from search: '.$best->map(fn ($piece) => "{$piece['title']} ({$piece['traffic']['clicks']})")->implode('; ').'.';
        }
        $lines[] = 'For anything else, send a request to your account lead.';

        return [implode("\n\n", $lines), [...$waiting->pluck('ref'), ...$best->pluck('ref')]];
    }

    private function piece(Client $client, Article $article): array
    {
        return [
            'id' => $article->id, 'title' => $article->title, 'type' => $article->content_type?->label() ?? 'Article', 'due' => $article->due_date?->toDateString(), 'status' => $article->stage->clientLabel(),
            'url' => $article->published_url, 'published_at' => $article->published_at?->toDateString(), 'keyword' => $article->primary_keyword, 'volume' => $article->expected_volume, 'words' => $article->stage->isDone() ? $article->word_count : null,
            ...$client->show_writer_names ? ['writer' => $article->writer?->name] : [], 'can' => ['decide' => $article->stage === ArticleStage::ClientReview],
        ];
    }
}
