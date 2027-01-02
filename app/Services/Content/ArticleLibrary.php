<?php

namespace App\Services\Content;

use App\Enums\ActivityEvent;
use App\Enums\ArticleStage;
use App\Enums\UserRole;
use App\Models\Article;
use App\Models\Client;
use App\Models\LeadProposal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Sales\OutreachReview;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Scored pieces of every client somebody may open, to find good work and the people who made it. */
class ArticleLibrary
{
    /** The Team Leader's score counts; the AI score only stands in for it. */
    private const SCORE = "(select %s from article_scores s where s.article_id = articles.id and s.tier is not null order by (s.score_type = 'human') desc, s.id desc limit 1)";

    private const MAX_EXAMPLES = 6;

    public function __construct(private ActivityLogger $activity) {}

    public function search(Workspace $workspace, User $user, array $filters): LengthAwarePaginator
    {
        $score = sprintf(self::SCORE, 's.overall_score');

        return Pagination::paginate($this->scored($workspace, $user)->with(['client:id,name,slug,industry', 'writer:id,name', 'pillar:id,name'])
            ->select('articles.*')->selectRaw("$score as score")->selectRaw(sprintf(self::SCORE, 's.score_type').' as scored_by')
            ->when($filters['industry'] ?? null, fn (Builder $q, $industry) => $q->whereHas('client', fn ($q) => $q->where('industry', $industry)))
            ->when($filters['writer_id'] ?? null, fn (Builder $q, $id) => $q->where('assigned_writer_id', $id))
            ->when($filters['score'] ?? null, fn (Builder $q, $least) => $q->whereRaw("$score >= ?", [$least]))
            ->when($filters['published'] ?? false, fn (Builder $q) => $q->where('stage', ArticleStage::Published)->whereNotNull('published_url'))
            ->when(trim((string) ($filters['search'] ?? '')), fn (Builder $q, $search) => $q->where(fn ($q) => $q->whereLike('title', "%$search%")->orWhereLike('primary_keyword', "%$search%")->orWhereRaw('tags::text ilike ?', ["%$search%"])
                ->orWhereHas('pillar', fn ($q) => $q->whereLike('name', "%$search%"))->orWhereHas('calendarEntry', fn ($q) => $q->whereLike('topic', "%$search%"))))
            ->orderByDesc('score')->latest('id'), $filters);
    }

    public function row(Article $article): array
    {
        $live = $article->stage === ArticleStage::Published && filled($article->published_url);

        return ['id' => $article->id, 'title' => $article->title, 'keyword' => $article->primary_keyword, 'topic' => $article->pillar?->name, 'type' => $article->content_type?->label(), 'client' => $article->client->only(['name', 'slug', 'industry']), 'writer' => $article->writer?->name,
            'score' => (int) $article->score, 'by_leader' => $article->scored_by === 'human', 'url' => $live ? $article->published_url : null];
    }

    /** @return array{industries: list<string>, writers: list<array>, proposals: list<array>} only what this person can already see */
    public function choices(Workspace $workspace, User $user): array
    {
        $pieces = $this->scored($workspace, $user);

        return [
            'industries' => Client::query()->whereIn('id', (clone $pieces)->select('client_id'))->whereNotNull('industry')->distinct()->orderBy('industry')->pluck('industry')->all(),
            'writers' => User::query()->whereIn('id', (clone $pieces)->select('assigned_writer_id'))->orderBy('name')->get(['id', 'name'])->map(fn (User $writer) => ['value' => $writer->id, 'label' => $writer->name])->all(),
            'proposals' => $user->hasPermission('sales.proposals.update', $workspace) ? LeadProposal::query()->whereBelongsTo($workspace)->whereNotNull('content')->with('lead:id,company')->latest('id')->limit(200)->get()->map(fn (LeadProposal $proposal) => ['value' => $proposal->id, 'label' => $proposal->lead->company, 'pieces' => array_column($proposal->content['examples'] ?? [], 'id')])->all() : [],
        ];
    }

    /** Shows the title and link of a live piece on a proposal page, or takes them off. Nothing else about the client or the piece is shared. */
    public function useInProposal(Workspace $workspace, User $user, Article $article, int $proposalId, bool $use): void
    {
        abort_unless($user->hasPermission('sales.proposals.update', $workspace), 403);
        DB::transaction(function () use ($workspace, $user, $article, $proposalId, $use): void {
            $proposal = LeadProposal::query()->whereBelongsTo($workspace)->lockForUpdate()->findOrFail($proposalId);
            $examples = array_values(array_filter($proposal->content['examples'] ?? [], fn (array $example) => $example['id'] !== $article->id));
            if ($use) {
                if ($article->stage !== ArticleStage::Published || blank($article->published_url)) {
                    throw ValidationException::withMessages(['proposal' => 'Only a piece that is live can be shown.']);
                }
                if (blank($proposal->content)) {
                    throw ValidationException::withMessages(['proposal' => 'Write the proposal first.']);
                }
                if (count($examples) >= self::MAX_EXAMPLES) {
                    throw ValidationException::withMessages(['proposal' => 'A proposal shows at most '.self::MAX_EXAMPLES.' examples.']);
                }
                $examples[] = ['id' => $article->id, 'title' => $article->title, 'url' => $article->published_url];
            }
            $proposal->update(['content' => [...$proposal->content ?? [], 'examples' => $examples]]);
            OutreachReview::hold($workspace);
            $this->activity->log(ActivityEvent::ProposalExamplesChanged, $workspace, $user, $proposal, ['name' => $proposal->lead->company, 'pieces' => count($examples)]);
        });
    }

    /** @return Builder<Article> */
    private function scored(Workspace $workspace, User $user): Builder
    {
        abort_unless($user->hasPermission('delivery.articles.view', $workspace) && $user->hasPermission('delivery.scores.view', $workspace), 403);

        return Article::query()->whereBelongsTo($workspace)->whereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id'))
            // As in ArticlePolicy: a writer sees their own delivery work, not a colleague's.
            ->when($user->roleInWorkspace($workspace) === UserRole::Writer, fn (Builder $q) => $q->where('assigned_writer_id', $user->id))
            ->whereHas('scores', fn ($q) => $q->whereNotNull('tier'));
    }
}
