<?php

namespace App\Services\People;

use App\Enums\ActivityEvent;
use App\Enums\ArticleStage;
use App\Enums\DeliveryScoreCategory;
use App\Enums\UserRole;
use App\Models\Article;
use App\Models\ArticleScore;
use App\Models\ArticleTransition;
use App\Models\Client;
use App\Models\TrainingModule;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterProfile;
use App\Services\Audit\ActivityLogger;
use App\Services\DateTime\DateTimePreferenceService;
use App\Services\Delivery\PiecePerformance;
use App\Services\Platform\PortalDefaults;
use App\Support\Tenancy\DatabaseContext;
use App\Support\WriterTopics;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class WriterService
{
    public const ONBOARDING = ['Contract signed', 'Writer preferences form', 'Training Manual core chapters', 'Bough style guide', 'AI policy', 'Paid test article', 'Portal, Slack and invoicing basics'];

    /** Of 20. Below it a category is an area to improve. */
    private const GOOD_CATEGORY = 16;

    private const ADVICE = [
        'structure' => 'Follow the outline, and give every section one clear point.',
        'grammar' => 'Read the piece aloud once and run a spelling check before you submit.',
        'eeat' => 'Name primary sources, and add first-hand detail from the client.',
        'uniqueness' => 'Add something the top results do not have, such as the client’s own data or examples.',
        'brief' => 'Go through the brief line by line before you submit.',
    ];

    public function __construct(private ActivityLogger $activity, private DateTimePreferenceService $dates, private PiecePerformance $figures) {}

    /** Team Leaders see writers who share a client with them, or who report to them. */
    public function visible(Workspace $workspace, User $user): Collection
    {
        abort_unless($user->hasPermission('people.writers.view', $workspace), 403);

        return $this->writers($workspace)
            ->when($user->roleInWorkspace($workspace) === UserRole::TeamLeader, fn ($query) => $query->where(fn ($q) => $q
                ->whereHas('clientAccess', fn ($c) => $c->whereIn('clients.id', $user->grantedClients($workspace->id)->select('clients.id')))
                ->orWhereIn('id', WriterProfile::query()->where('workspace_id', $workspace->id)->where('team_leader_id', $user->id)->select('user_id'))))
            ->orderBy('name')->get();
    }

    public function list(Workspace $workspace, User $user): array
    {
        $writers = $this->visible($workspace, $user);
        $profiles = $this->profiles($workspace, $writers);
        $stats = $this->stats($workspace, $writers->pluck('id'), now()->subDays(90)->toImmutable(), now()->toImmutable());

        return $writers->map(fn (User $writer) => $this->summary($writer, $profiles[$writer->id] ?? null, $stats[$writer->id] ?? null, $user->hasPermission('commercial.terms.view', $workspace)))->values()->all();
    }

    public function show(Workspace $workspace, User $user, int $id): array
    {
        $writer = $this->visible($workspace, $user)->firstWhere('id', $id) ?? abort(404);

        return $this->detail($workspace, $writer, $user->hasPermission('commercial.terms.view', $workspace), $user);
    }

    /** The writer's own profile and feedback. Includes their own rate, never anyone else's. */
    public function own(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('people.profile.view', $workspace), 403);
        $detail = $this->detail($workspace, $user, true);
        $profile = $this->profile($workspace, $user);

        return [...$detail, 'awards' => WriterRankingService::awards($workspace, $user->id), 'preferences' => (object) ($profile->preferences ?? []), 'questions' => config('writer_preferences'), 'favourite_drink' => $profile->favourite_drink,
            'onboarding' => array_map(fn ($step) => ['label' => $step, 'done' => (bool) ($profile->onboarding[$step] ?? false)], self::ONBOARDING)];
    }

    public function savePreferences(Workspace $workspace, User $user, array $ratings, ?string $drink): void
    {
        abort_unless($user->hasPermission('people.profile.update', $workspace), 403);
        $valid = [];
        foreach (config('writer_preferences') as $group => $items) {
            foreach ($items as $item) {
                $rating = $ratings["$group|$item"] ?? null;
                if ($rating === null || $rating === '') {
                    continue;
                }
                if (! in_array((int) $rating, range(1, 10), true)) {
                    throw ValidationException::withMessages(['preferences' => 'Rate each topic from 1 to 10.']);
                }
                $valid["$group|$item"] = (int) $rating;
            }
        }
        $profile = $this->profile($workspace, $user);
        $profile->fill(['preferences' => $valid, 'favourite_drink' => $drink, 'onboarding' => [...($profile->onboarding ?? []), 'Writer preferences form' => count($valid) > 0]])->save();
    }

    public function update(Workspace $workspace, User $actor, int $id, array $data): WriterProfile
    {
        abort_unless($actor->hasPermission('people.writers.update', $workspace), 403);
        $writer = $this->writers($workspace)->findOrFail($id);
        if (! empty($data['team_leader_id']) && User::query()->find($data['team_leader_id'])?->roleInWorkspace($workspace) !== UserRole::TeamLeader) {
            throw ValidationException::withMessages(['team_leader_id' => 'Choose an active team leader of this workspace.']);
        }
        if (array_key_exists('word_rate', $data)) {
            abort_unless($actor->hasPermission('commercial.terms.update', $workspace), 403);
        }
        $profile = $this->profile($workspace, $writer);
        $profile->fill(Arr::only($data, ['team_leader_id', 'word_rate', 'hours_per_week', 'location', 'slack']));
        if (isset($data['onboarding'])) {
            $profile->onboarding = array_map('boolval', Arr::only($data['onboarding'], self::ONBOARDING));
        }
        $fields = array_keys($profile->getDirty());
        $profile->save();
        $this->activity->log(ActivityEvent::WriterProfileUpdated, $workspace, $actor, $writer, ['name' => $writer->name, 'fields' => $fields]);

        return $profile;
    }

    /**
     * Best writers for a topic and type: account writer first, then their
     * ratings, quality and the hours they have left this week.
     *
     * @param  ?string  $type  key of the content type
     */
    public function match(Workspace $workspace, User $user, ?string $industry, ?string $type, ?Client $client = null, ?int $words = null): array
    {
        $writers = $client
            ? User::query()->assignableToClient($client)->whereHas('memberships', fn ($m) => $m->where('workspace_id', $workspace->id)->where('role', UserRole::Writer))->get()
            : $this->visible($workspace, $user);
        abort_unless($user->hasPermission('people.writers.view', $workspace), 403);
        $profiles = $this->profiles($workspace, $writers);
        $stats = $this->stats($workspace, $writers->pluck('id'), now()->subDays(90)->toImmutable(), now()->toImmutable());
        $planned = $this->plannedHours($workspace, $writers->pluck('id'));
        [$sector, $format] = [WriterTopics::sector($industry), WriterTopics::type($type, $words)];

        return $writers->map(function (User $writer) use ($profiles, $stats, $planned, $sector, $format, $client) {
            $profile = $profiles[$writer->id] ?? null;
            $topicRating = $sector ? ($profile->preferences["Industry sector|$sector"] ?? null) : null;
            $typeRating = $format ? ($profile->preferences["Content type|$format"] ?? null) : null;
            $free = $profile?->hours_per_week === null ? null : max(0, (int) round($profile->hours_per_week - ($planned[$writer->id] ?? 0)));
            $score = $stats[$writer->id]['score'] ?? null;
            $account = $client?->lead_writer_id === $writer->id;

            return ['id' => $writer->id, 'name' => $writer->name, 'account_writer' => $account, 'industry_rating' => $topicRating, 'type_rating' => $typeRating, 'score' => $score, 'hours' => $profile?->hours_per_week, 'free_hours' => $free,
                'fit' => (int) round(($account ? 25 : 0) + ($topicRating ?? 0) * 4 + ($typeRating ?? 0) * 3 + ($score ?? 0) * .3 + min($free ?? 0, 20))];
        })->sortByDesc('fit')->values()->all();
    }

    /**
     * Hours of writing that are due within a week or late, at the standard writing speed.
     *
     * @return array<int, float>
     */
    public function plannedHours(Workspace $workspace, iterable $ids): array
    {
        $speed = max(1, PortalDefaults::get('writer_words_per_hour'));

        // Totals only, over all of the writer’s work in the workspace.
        return DatabaseContext::forWorkspace($workspace, fn () => Article::query()->whereBelongsTo($workspace)->whereIn('assigned_writer_id', collect($ids))->whereIn('stage', ArticleStage::writerEditable())
            ->whereNotNull('due_date')->where('due_date', '<=', CarbonImmutable::now($this->dates->workspaceBusinessPreferences($workspace)['timezone'])->addDays(7)->toDateString())->get(['id', 'assigned_writer_id', 'word_count', 'word_target'])
            ->groupBy('assigned_writer_id')->map(fn (Collection $pieces) => $pieces->sum(fn (Article $piece) => max(0, ($piece->word_target ?? PortalDefaults::get('planned_piece_words')) - (int) $piece->word_count)) / $speed)->all());
    }

    /**
     * Output per writer for pieces the client approved in the period.
     *
     * @return array<int, array{pieces: int, words: int, cost: ?float, score: ?int, on_time: ?int}>
     */
    public function stats(Workspace $workspace, iterable $ids, CarbonImmutable $from, CarbonImmutable $to): array
    {
        // Totals only, over all of the writer’s work in the workspace.
        return DatabaseContext::forWorkspace($workspace, function () use ($workspace, $ids, $from, $to) {
            $articles = Article::query()->whereBelongsTo($workspace)->whereIn('assigned_writer_id', collect($ids))->whereIn('stage', ArticleStage::done())
                ->whereBetween('client_approved_at', [$from->utc(), $to->utc()])->with('latestHumanScore')
                ->get(['id', 'workspace_id', 'assigned_writer_id', 'word_count', 'word_target', 'writer_rate', 'writer_rate_type', 'submitted_at', 'due_date']);

            return $articles->groupBy('assigned_writer_id')->map(function (Collection $pieces) {
                $dated = $pieces->filter(fn ($piece) => $piece->due_date && $piece->submitted_at);
                $scores = $pieces->map(fn ($piece) => $piece->latestHumanScore?->overall_score)->filter();
                $unpriced = $pieces->contains(fn ($piece) => $piece->writer_rate === null);

                return [
                    'pieces' => $pieces->count(), 'words' => (int) $pieces->sum('word_count'),
                    // A total with unpriced pieces would be too low, so it is withheld instead.
                    'cost' => $unpriced ? null : round($pieces->sum(fn ($piece) => self::amount($piece)), 2),
                    'score' => $scores->isEmpty() ? null : (int) round($scores->avg()),
                    'on_time' => $dated->isEmpty() ? null : (int) round(100 * $dated->filter(fn ($piece) => $piece->submitted_at->toDateString() <= $piece->due_date->toDateString())->count() / $dated->count()),
                ];
            })->all();

        });
    }

    public static function amount(Article $article): float
    {
        return $article->writer_rate_type === 'per_piece' ? (float) $article->writer_rate : round($article->billableWords() * (float) $article->writer_rate, 2);
    }

    public function writers(Workspace $workspace)
    {
        return User::query()->activeIn($workspace)->whereHas('memberships', fn ($m) => $m->where('workspace_id', $workspace->id)->where('is_active', true)->where('role', UserRole::Writer));
    }

    /** @param ?User $viewer staff who look at the writer; they see titles and notes only of clients they may open */
    private function detail(Workspace $workspace, User $writer, bool $withRate, ?User $viewer = null): array
    {
        $timezone = $this->dates->workspaceBusinessPreferences($workspace)['timezone'];
        $stats = $this->stats($workspace, [$writer->id], now()->subDays(90)->toImmutable(), now()->toImmutable())[$writer->id] ?? null;
        $scores = ArticleScore::query()->where('article_scores.workspace_id', $workspace->id)->whereNotNull('tier')->whereHas('article', fn ($q) => $q->where('assigned_writer_id', $writer->id))->with(['article:id,title,client_id', 'article.client:id,name'])->latest('id')->limit(200)->get();
        $human = $scores->where('score_type.value', 'human');
        $averages = $human->isEmpty() ? null : array_map(fn ($category) => ['key' => $category->value, 'label' => $category->label(), 'value' => round($human->avg(fn ($score) => $score->category_scores[$category->value] ?? 0), 1)], DeliveryScoreCategory::cases());
        $improve = collect($averages)->where('value', '<', self::GOOD_CATEGORY)->sortBy('value')->map(fn ($row) => [...$row, 'advice' => self::ADVICE[$row['key']]])->values();
        $clients = $viewer ? Client::query()->visibleTo($viewer, $workspace)->pluck('clients.id') : null;
        $open = fn (Article $article) => $clients === null || $clients->contains($article->client_id);

        return [
            ...$this->summary($writer, $profile = $this->profiles($workspace, collect([$writer]))[$writer->id] ?? null, $stats, $withRate),
            'favourite_drink' => $profile?->favourite_drink,
            'categories' => $averages,
            'improve' => $improve,
            'suggested_training' => $this->suggestedTraining($workspace, $writer, $improve->pluck('key')),
            'recent' => $scores->filter(fn ($score) => $open($score->article))->groupBy('article_id')->map(function ($group) {
                $ai = $group->firstWhere('score_type.value', 'ai');
                $lead = $group->firstWhere('score_type.value', 'human');

                return ['id' => $group->first()->article_id, 'title' => $group->first()->article->title, 'client' => $group->first()->article->client?->name, 'ai' => $ai?->overall_score, 'team_leader' => $lead?->overall_score,
                    'difference' => $ai && $lead ? $lead->overall_score - $ai->overall_score : null, 'date' => $group->first()->created_at?->toISOString()];
            })->take(20)->values(),
            'months' => $this->months($workspace, $writer, $scores, $timezone),
            'timeline' => $this->timeline($workspace, $writer, $human->filter(fn ($score) => filled($score->feedback) && $open($score->article)), $open),
            'performance' => $this->performance($workspace, $writer, $clients),
        ];
    }

    /** The last six months, also the empty ones. Pieces and words count in the month the client approved them. */
    private function months(Workspace $workspace, User $writer, Collection $scores, string $timezone): array
    {
        $first = now($timezone)->startOfMonth()->subMonths(5)->toImmutable();
        $month = fn ($date) => $date->copy()->setTimezone($timezone)->format('Y-m');
        $average = fn (?Collection $group, string $type) => ($of = $group?->where('score_type.value', $type)) && $of->isNotEmpty() ? (int) round($of->avg('overall_score')) : null;
        $pieces = DatabaseContext::forWorkspace($workspace, fn () => Article::query()->whereBelongsTo($workspace)->where('assigned_writer_id', $writer->id)->whereIn('stage', ArticleStage::done())->where('client_approved_at', '>=', $first->utc())->get(['id', 'word_count', 'client_approved_at']))->groupBy(fn ($piece) => $month($piece->client_approved_at));
        $scores = $scores->groupBy(fn ($score) => $month($score->created_at));

        return array_map(function (int $offset) use ($first, $average, $pieces, $scores) {
            $key = $first->addMonths($offset)->format('Y-m');

            return ['month' => $key, 'ai' => $average($scores->get($key), 'ai'), 'team_leader' => $average($scores->get($key), 'human'), 'pieces' => $pieces->get($key)?->count() ?? 0, 'words' => (int) $pieces->get($key)?->sum('word_count')];
        }, range(0, 5));
    }

    /** Notes with a score, and why a piece came back. A client is not named to the writer. */
    private function timeline(Workspace $workspace, User $writer, Collection $scores, Closure $open): Collection
    {
        $returned = ArticleTransition::query()->whereBelongsTo($workspace)->whereNotNull('note')->whereIn('to_stage', [ArticleStage::Writing, ArticleStage::Revisions])->whereHas('article', fn ($q) => $q->where('assigned_writer_id', $writer->id))
            ->with(['article:id,title,client_id', 'user:id,name'])->latest('id')->limit(40)->get()->filter(fn ($move) => $move->article && $open($move->article));
        $scores->loadMissing('scorer:id,name');

        return $scores->map(fn ($score) => ['key' => "s$score->id", 'id' => $score->article_id, 'title' => $score->article->title, 'text' => $score->feedback, 'score' => $score->overall_score, 'by' => $score->scorer?->name, 'at' => $score->created_at?->toISOString()])
            ->concat($returned->map(fn ($move) => ['key' => "m$move->id", 'id' => $move->article_id, 'title' => $move->article->title, 'text' => $move->note, 'score' => null, 'by' => $move->from_stage === ArticleStage::ClientReview ? 'Client changes' : $move->user?->name, 'at' => $move->created_at?->toISOString()]))
            ->sortByDesc('at')->take(20)->values();
    }

    /** What the latest live pieces do. A figure without data stays empty, never zero. */
    private function performance(Workspace $workspace, User $writer, ?Collection $clients): Collection
    {
        $pieces = Article::query()->whereBelongsTo($workspace)->where('assigned_writer_id', $writer->id)->where('stage', ArticleStage::Published)->whereNotNull('published_url')->when($clients, fn ($q) => $q->whereIn('client_id', $clients))->latest('published_at')->limit(20)->get();
        $figures = $this->figures->forPieces($pieces);

        return $pieces->map(fn (Article $piece) => ['id' => $piece->id, 'title' => $piece->title, 'type' => $piece->content_type?->label(), 'live' => $piece->published_at?->toISOString(), 'url' => $piece->published_url,
            ...Arr::only($figures[$piece->id] ?? [], ['keywords', 'clicks', 'best_position', 'enquiries'])]);
    }

    /** Published modules about the areas a writer scores low in, that they have not finished. */
    private function suggestedTraining(Workspace $workspace, User $writer, Collection $categories): Collection
    {
        return $categories->isEmpty() ? collect() : TrainingModule::query()->whereBelongsTo($workspace)->where('is_published', true)->whereIn('score_category', $categories)
            ->whereDoesntHave('results', fn ($q) => $q->where('user_id', $writer->id)->whereNotNull('completed_at'))->orderBy('title')->limit(5)->get(['id', 'title', 'score_category']);
    }

    private function summary(User $writer, ?WriterProfile $profile, ?array $stats, bool $withRate): array
    {
        $best = fn (int $group) => collect($profile->preferences ?? [])->filter(fn ($rating, $key) => str_starts_with($key, array_keys(config('writer_preferences'))[$group].'|') && $rating >= 7)->sortDesc()->keys()->take(3)->map(fn ($key) => explode('|', $key, 2)[1])->values();

        return [
            'id' => $writer->id, 'name' => $writer->name, 'email' => $writer->email, 'phone' => $writer->phone, 'location' => $profile?->location, 'slack' => $profile?->slack, 'hours' => $profile?->hours_per_week,
            'team_leader' => $profile?->teamLeader?->name, 'team_leader_id' => $profile?->team_leader_id, 'niches' => $best(0), 'types' => $best(1),
            'pieces' => $stats['pieces'] ?? 0, 'words' => $stats['words'] ?? 0, 'score' => $stats['score'] ?? null, 'tier' => isset($stats['score']) ? DeliveryScoreCategory::tier($stats['score']) : null, 'on_time' => $stats['on_time'] ?? null,
            'onboarding_done' => count(array_filter($profile->onboarding ?? [])), 'onboarding_total' => count(self::ONBOARDING), 'onboarding_steps' => (object) ($profile->onboarding ?? []), 'onboarding_labels' => self::ONBOARDING,
            ...$withRate ? ['word_rate' => $profile?->word_rate] : [],
        ];
    }

    private function profile(Workspace $workspace, User $writer): WriterProfile
    {
        return WriterProfile::query()->createOrFirst(['workspace_id' => $workspace->id, 'user_id' => $writer->id])->refresh();
    }

    private function profiles(Workspace $workspace, Collection $writers): Collection
    {
        return WriterProfile::query()->whereBelongsTo($workspace)->whereIn('user_id', $writers->pluck('id'))->with('teamLeader:id,name')->get()->keyBy('user_id');
    }
}
