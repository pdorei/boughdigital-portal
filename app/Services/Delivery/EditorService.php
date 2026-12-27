<?php

namespace App\Services\Delivery;

use App\Enums\ArticleStage;
use App\Enums\ContentType;
use App\Enums\DeliveryScoreCategory;
use App\Enums\SocialPlatform;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\Client;
use App\Models\ContentGeneration;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Clients\ClientAiConfigService;
use App\Services\Connectors\ServiceConnections;
use App\Services\Connectors\WordPressService;
use App\Services\Content\ContentTypeService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Platform\PortalDefaults;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** What the editor, upload queue and "my work" show, plus comments and writing help. */
class EditorService
{
    public function __construct(private DeliveryWorkflowService $workflow, private PortalNotifier $notifier, private AiService $ai, private ContentTypeService $types, private ServiceConnections $connections, private PiecePerformance $performance) {}

    public function find(Workspace $workspace, User $user, int $id): Article
    {
        $article = Article::query()->whereBelongsTo($workspace)->with('client.workspace')->findOrFail($id);
        abort_unless($user->can('view', $article), 404);

        return $article;
    }

    public function show(Article $article, User $user): array
    {
        $workspace = $article->workspace_id;
        $manages = $user->hasPermission('delivery.workflow.manage', $workspace);
        $scores = $user->hasPermission('delivery.scores.view', $workspace);
        $article->loadMissing('writer:id,name');
        $process = collect($this->types->all($workspace))->firstWhere('value', $article->content_type?->value);
        $rules = ContentTypeService::rulesOf($article);

        return [
            ...$article->only(['id', 'title', 'revision', 'word_target', 'word_count', 'primary_keyword', 'published_url', 'brief_doc_url', 'draft_doc_url', 'expected_volume', 'delivery_method']), 'body' => (string) $article->content_body, 'secondary_keywords' => $article->secondary_keywords ?? [],
            'stage' => $article->stage?->value, 'stage_label' => $article->stage?->label() ?? 'Not in delivery', 'content_type' => $article->content_type?->value, 'due_date' => $article->due_date?->toDateString(),
            'process' => $process ? Arr::except($process, ['rules', 'points_missing']) : null, 'brief' => (object) ($article->brief ?? []), 'client' => $article->client->only(['id', 'name', 'slug']), 'writer' => $article->writer?->only(['id', 'name']),
            'collaboration' => CollaborationService::enabled() && $article->stage ? ['url' => config('portal.collaboration.url'), 'document' => CollaborationService::document($article)] : null,
            'updated_at' => $article->updated_at?->toISOString(), 'actions' => $this->workflow->actions($user, $article), 'leader_note' => $this->workflow->leaderNote($user, $article),
            'steps' => array_values(array_map(fn (ArticleStage $stage) => ['value' => $stage->value, 'label' => $stage->label()], array_filter(ArticleStage::cases(), fn (ArticleStage $stage) => $stage === $article->stage || match ($stage) {
                ArticleStage::AiCheck => $rules['ai_check'], ArticleStage::ClientReview => $rules['client_review'], default => true,
            }))),
            'review' => ['points' => $rules['checklist'], 'ticked' => DeliveryWorkflowService::ticked($article), 'missing' => ($process['points_missing'] ?? false) && ! $rules['checklist'], 'can_tick' => $rules['checklist'] && $this->workflow->mayRelease($user, $article)],
            'posts' => $article->content_type?->value === ContentType::Social->value ? ['platforms' => array_map(fn (SocialPlatform $platform) => ['value' => $platform->value, 'label' => $platform->label(), 'limit' => $platform->limit()], SocialPlatform::cases()), 'dates' => (object) ($article->metadata['post_dates'] ?? []), 'website' => $article->client->website_url] : null,
            'has_template' => filled($rules['article_template']),
            'transitions' => $article->transitions()->with('user:id,name')->latest('id')->limit(50)->get()->map(fn ($row) => ['id' => $row->id, 'to' => ArticleStage::tryFrom((string) ($row->to_stage->value ?? $row->to_stage))?->label(), 'by' => $row->user?->name, 'note' => $row->note, 'at' => $row->created_at?->toISOString()]),
            'versions' => $article->versions()->with('user:id,name')->latest('revision')->limit(50)->get(['id', 'article_id', 'user_id', 'revision', 'reason', 'word_count', 'created_at'])->map(fn ($row) => ['id' => $row->id, 'revision' => $row->revision, 'reason' => $row->reason, 'words' => $row->word_count, 'by' => $row->user?->name, 'at' => $row->created_at?->toISOString()]),
            'brief_versions' => $manages || $article->assigned_writer_id === $user->id ? $article->briefVersions()->with('user:id,name')->latest('version')->limit(30)->get()->map(fn ($row) => ['id' => $row->id, 'version' => $row->version, 'source' => $row->source, 'brief' => $row->brief, 'by' => $row->user?->name, 'at' => $row->created_at?->toISOString()]) : [],
            'generations' => ContentGeneration::query()->whereBelongsTo($article)->whereIn('kind', $manages ? ['brief', 'draft', 'posts'] : ['draft', 'posts'])->latest('id')->limit(6)->get()->unique('kind')->map(fn ($row) => [...$row->only(['id', 'kind', 'status', 'message']), 'placed' => $row->result['placed'] ?? null])->values(),
            'results' => $this->performance->forPieces(collect([$article]))[$article->id] ?? null,
            'delivery_methods' => $manages ? ContentTypeService::deliveryMethods($article) : [], 'usual_delivery' => $article->client->delivery_method,
            'comments' => $user->hasPermission('delivery.comments.view', $workspace) ? $article->comments()->with('user:id,name')->oldest('id')->get()->map(fn (ArticleComment $row) => ['id' => $row->id, 'body' => $row->body, 'anchor' => $row->anchor, 'from_client' => $row->from_client, 'resolved' => $row->resolved_at !== null, 'by' => $row->from_client ? 'Client' : $row->user?->name, 'at' => $row->created_at?->toISOString()]) : [],
            'scores' => $scores ? $article->scores()->whereNotNull('tier')->with('promptVersion.prompt:id,name')->latest('id')->limit(10)->get()->map(fn ($row) => ['id' => $row->id, 'type' => $row->score_type->value, 'total' => $row->overall_score, 'tier' => $row->tier, 'categories' => $row->category_scores, 'notes' => $row->feedback, 'current' => $row->article_revision === $article->revision, 'at' => $row->created_at?->toISOString(),
                // Notes for the Team Leader stay with the people who run the work.
                ...$manages ? ['details' => $row->details, 'action' => DeliveryScoreCategory::action($row->overall_score), 'prompt' => $row->promptVersion ? "{$row->promptVersion->prompt->name}, version {$row->promptVersion->version}" : null] : []]) : [],
            'score_categories' => array_map(fn ($category) => ['value' => $category->value, 'label' => $category->label()], DeliveryScoreCategory::cases()),
            'google_docs' => $manages && $this->connections->allows('drive.file', $workspace),
            'word_tolerance' => PortalDefaults::get('word_tolerance_percent'), 'ai_available' => $this->ai->isAvailable(), 'prompts' => $this->prompts($article, $user),
            'writers' => $manages && $user->hasPermission('delivery.articles.assign', $workspace) ? $this->writers($article->client) : [],
            'word_range' => $article->word_target ? [(int) ceil($article->word_target * (1 - PortalDefaults::get('word_tolerance_percent') / 100)), (int) floor($article->word_target * (1 + PortalDefaults::get('word_tolerance_percent') / 100))] : null,
            'can' => ['ai_score' => $manages && $scores && in_array($article->stage, [ArticleStage::TlEdit, ArticleStage::Revisions], true), 'draft' => $article->stage !== null && $article->stage !== ArticleStage::NotStarted && $user->can('update', $article), 'edit' => $article->stage !== null && $user->can('update', $article), 'manage' => $article->stage !== null && $manages && ! $article->stage->isDone(), 'assign' => $manages && $user->hasPermission('delivery.articles.assign', $workspace), 'plan_posts' => $article->stage !== null && $manages, 'score' => $scores && $user->can('score', $article) && in_array($article->stage, [ArticleStage::TlEdit, ArticleStage::ClientReview], true), 'comment' => $user->hasPermission('delivery.comments.create', $workspace)],
        ];
    }

    /** What Claude is asked to do with this piece, and the client's own instructions for writers. */
    private function prompts(Article $article, User $user): array
    {
        $rows = array_map(function (string $key): array {
            $prompt = $this->ai->find($key);

            return ['name' => $prompt->name, 'text' => $prompt->currentVersion->system, 'verified' => $prompt->currentVersion->verified_at !== null];
        }, ['delivery.self_check', 'delivery.score']);
        $own = $user->hasPermission('operations.ai_config.view', $article->workspace_id) ? $article->client->aiConfig : null;

        $text = $own ? implode("\n\n", array_filter([$own->brand_tone, $own->writing_preferences, $own->custom_instructions])) : '';

        return $text !== '' ? [['name' => 'Instructions for this client', 'text' => $text, 'verified' => true], ...$rows] : $rows;
    }

    public function comment(Article $article, User $user, string $body, ?string $anchor): void
    {
        abort_unless($user->hasPermission('delivery.comments.create', $article->workspace_id), 403);
        $comment = $article->comments()->create(['workspace_id' => $article->workspace_id, 'user_id' => $user->id, 'body' => $body, 'anchor' => $anchor]);
        $people = array_diff(array_filter([$article->assigned_writer_id, $article->client->team_leader_id]), [$user->id]);
        $this->notifier->send($article->workspace_id, $people, 'piece.comment', "{$user->name} commented on \"{$article->title}\".", "editor/$article->id", (string) $comment->id);
    }

    public function resolve(Article $article, User $user, int $id): void
    {
        abort_unless($user->hasPermission('delivery.comments.create', $article->workspace_id), 403);
        $article->comments()->findOrFail($id)->update(['resolved_at' => now(), 'resolved_by' => $user->id]);
    }

    /** The writer's own check before submitting. Nothing is saved. */
    public function selfCheck(Article $article, User $user): string
    {
        abort_unless($user->can('update', $article), 403);
        if (! $this->ai->isAvailable()) {
            throw ValidationException::withMessages(['ai' => 'Claude is not connected or its monthly budget is used up.']);
        }
        try {
            return $this->ai->text('delivery.self_check', ['brief' => json_encode($article->brief ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'guidelines' => app(ClientAiConfigService::class)->asText($article->client), 'body' => strip_tags((string) $article->content_body)], $article->workspace_id, $article->client, $user, maxTokens: 2500, articleId: $article->id);
        } catch (ClaudeException $exception) {
            throw ValidationException::withMessages(['ai' => $exception->getMessage()]);
        }
    }

    /** Next to the text: what is due next and what was finished last. */
    public function worklist(Workspace $workspace, User $user): array
    {
        return ['next' => array_map($this->row(...), $this->pieces($workspace, $user, ['view' => 'open', 'per_page' => 8])->items()), 'finished' => array_map($this->row(...), $this->pieces($workspace, $user, ['view' => 'finished', 'per_page' => 8])->items())];
    }

    /** Every piece this person may open, for the list of pieces. */
    public function pieces(Workspace $workspace, User $user, array $filters): LengthAwarePaginator
    {
        abort_unless($user->hasPermission('delivery.articles.view', $workspace), 403);
        $view = $filters['view'] ?? 'open';

        return Pagination::paginate(Article::query()->whereBelongsTo($workspace)->whereNotNull('stage')->with(['client:id,name,slug', 'writer:id,name'])
            ->whereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id'))
            // As in ArticlePolicy: a writer sees their own delivery work, not a colleague's.
            ->when($user->roleInWorkspace($workspace) === UserRole::Writer, fn (Builder $q) => $q->where('assigned_writer_id', $user->id))
            ->when($view === 'open', fn (Builder $q) => $q->whereNotIn('stage', ArticleStage::done()))->when($view === 'finished', fn (Builder $q) => $q->whereIn('stage', ArticleStage::done()))
            ->when(ArticleStage::tryFrom((string) ($filters['stage'] ?? '')), fn (Builder $q, $stage) => $q->where('stage', $stage))
            ->when($filters['type'] ?? null, fn (Builder $q, $type) => $q->where('content_type', (string) $type))
            ->when($filters['client_id'] ?? null, fn (Builder $q, $id) => $q->where('client_id', (int) $id))
            ->when(trim((string) ($filters['search'] ?? '')), fn (Builder $q, $search) => $q->where(fn ($q) => $q->whereLike('title', "%$search%")->orWhereLike('primary_keyword', "%$search%")))
            ->orderByRaw($view === 'finished' ? 'client_approved_at desc nulls last' : 'due_date nulls last')->latest('id'), $filters);
    }

    public function row(Article $article): array
    {
        return ['id' => $article->id, 'title' => $article->title, 'keyword' => $article->primary_keyword, 'client' => $article->client->only(['name', 'slug']), 'writer' => $article->writer?->name, 'type' => $article->content_type?->label(), 'stage' => $article->stage->value, 'stage_label' => $article->stage->label(), 'due' => $article->due_date?->toDateString(), 'words' => $article->word_count, 'target' => $article->word_target];
    }

    /** Client-approved pieces waiting for their live URL, and the ones published in the last 30 days. */
    public function uploads(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('delivery.uploads.view', $workspace), 403);
        $query = fn (): Builder => Article::query()->whereBelongsTo($workspace)->whereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id'))->with(['client:id,workspace_id,name,slug,website_url,delivery_method', 'client.integrations']);
        $row = fn (Article $article) => ['id' => $article->id, 'title' => $article->title, 'client' => $article->client->name, 'method' => $article->delivery_method ?? $article->client->delivery_method, 'client_slug' => $article->client->slug, 'website' => $article->client->website_url, 'doc_url' => $article->draft_doc_url, 'type' => $article->content_type?->label(), 'words' => $article->word_count, 'approved_at' => $article->client_approved_at?->toISOString(), 'published_at' => $article->published_at?->toISOString(), 'url' => $article->published_url, 'can_publish' => $publish = in_array('publish', $this->workflow->actions($user, $article), true),
            'wordpress_url' => $article->wordpress_url, 'can_wordpress' => $publish && ! $article->wordpress_id && WordPressService::ready($article->client)];

        return [
            'waiting' => $query()->whereIn('stage', [ArticleStage::Approved, ArticleStage::Delivered])->oldest('client_approved_at')->get()->filter(fn (Article $article) => ContentTypeService::rulesOf($article)['va_upload'])->map($row)->sortBy(fn (array $piece) => $piece['method'] !== 'VA upload to WordPress')->values(),
            'tasks' => $user->hasPermission('operations.tasks.view', $workspace) ? Task::query()->whereBelongsTo($workspace)->where(fn ($q) => $q->whereNull('client_id')->orWhereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id')))->where('status', '!=', TaskStatus::Completed)->where('assigned_to', $user->id)->with('client:id,name')->orderByRaw('due_date nulls last')->limit(25)->get()->map(fn (Task $task) => ['id' => $task->id, 'title' => $task->title, 'client' => $task->client?->name, 'due' => $task->due_date?->toDateString(), 'status' => $task->status->value, 'status_label' => $task->status->label()]) : [],
            'live' => $query()->where('stage', ArticleStage::Published)->where('published_at', '>=', now()->subDays(30))->latest('published_at')->limit(50)->get()->map($row),
        ];
    }

    /** The signed-in writer's own pieces. */
    public function assignments(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('people.profile.view', $workspace), 403);

        return Article::query()->whereBelongsTo($workspace)->where('assigned_writer_id', $user->id)->whereNotNull('stage')->whereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id'))
            ->with('client:id,name')->orderByRaw('due_date nulls last')->limit(200)->get()->pipe(function ($pieces) {
                $results = $this->performance->forPieces($pieces);

                return $pieces->each(fn (Article $article) => $article->setRelation('results', collect($results[$article->id] ?? [])));
            })->map(fn (Article $article) => [
                'results' => $article->getRelation('results')->isEmpty() ? null : $article->getRelation('results'),
                'id' => $article->id, 'title' => $article->title, 'client' => $article->client->name, 'type' => $article->content_type?->label(), 'due' => $article->due_date?->toDateString(), 'stage' => $article->stage->value, 'stage_label' => $article->stage->label(),
                'words' => $article->word_count, 'target' => $article->word_target, 'done' => $article->stage->isDone(), 'editable' => in_array($article->stage, ArticleStage::writerEditable(), true),
            ])->all();
    }

    private function writers(Client $client): array
    {
        return User::query()->assignableToClient($client)->whereHas('memberships', fn ($m) => $m->where('workspace_id', $client->workspace_id)->whereIn('role', [UserRole::Writer, UserRole::TeamLeader, UserRole::Admin]))->orderBy('name')->get(['users.id', 'name'])
            ->map(fn (User $writer) => ['value' => $writer->id, 'label' => $writer->name.($client->lead_writer_id === $writer->id ? ' (account writer)' : '')])->all();
    }
}
