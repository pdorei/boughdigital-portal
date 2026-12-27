<?php

namespace App\Services\People;

use App\Enums\ActivityEvent;
use App\Enums\ArticleStage;
use App\Models\Article;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\Workspace;
use App\Models\WriterAward;
use App\Services\Audit\ActivityLogger;
use App\Services\DateTime\DateTimePreferenceService;
use App\Services\Delivery\PiecePerformance;
use App\Services\Notifications\PortalNotifier;
use App\Support\Tenancy\DatabaseContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Compares writers over one month on four things that count the same: score, output, punctuality and what their live
 * pieces bring in. The portal proposes the writer of the month from it, and an Admin confirms or chooses someone else.
 */
class WriterRankingService
{
    /** How long a live piece counts for the results. */
    private const LIVE_MONTHS = 12;

    public function __construct(private WriterService $writers, private PiecePerformance $figures, private DateTimePreferenceService $dates, private PortalNotifier $notifier, private ActivityLogger $activity) {}

    public function show(Workspace $workspace, User $user, ?string $month = null): array
    {
        $month = $this->month($workspace, $month);
        $award = WriterAward::query()->where('workspace_id', $workspace->id)->where('month', $month->toDateString())->with('user:id,name')->first();
        $rows = $this->rank($workspace, $this->writers->visible($workspace, $user), $month);
        $confirms = $user->hasPermission('people.writers.update', $workspace);

        return [
            'month' => $month->format('Y-m'), 'months' => array_map(fn (int $back) => $this->latest($workspace)->subMonths($back)->format('Y-m'), range(0, 11)), 'rows' => $rows,
            // A Team Leader sees part of the writers, so a proposal from that list would mislead.
            'proposal' => $confirms && ! $award && ($rows[0]['points'] ?? null) !== null ? Arr::only($rows[0], ['id', 'name']) : null,
            'award' => $award ? ['id' => $award->user_id, 'name' => $award->user?->name] : null, 'can' => ['confirm' => $confirms],
        ];
    }

    public function confirm(Workspace $workspace, User $actor, string $month, int $writerId): WriterAward
    {
        abort_unless($actor->hasPermission('people.writers.update', $workspace), 403);
        $month = $this->month($workspace, $month);
        $row = collect($this->rank($workspace, $this->writers->visible($workspace, $actor), $month))->firstWhere('id', $writerId) ?? abort(404);
        if ($row['points'] === null) {
            throw ValidationException::withMessages(['writer' => 'This writer has no scored piece in that month.']);
        }
        $before = WriterAward::query()->whereBelongsTo($workspace)->whereDate('month', $month->toDateString())->first();
        $award = WriterAward::query()->updateOrCreate(['workspace_id' => $workspace->id, 'month' => $month->toDateString()], ['user_id' => $writerId, 'figures' => Arr::except($row, ['id', 'name']), 'confirmed_by' => $actor->id]);
        if ($before && $before->user_id !== $writerId) {
            // Chosen by mistake: the first writer no longer reads that they won.
            DatabaseContext::forWorkspace($workspace, fn () => UserNotification::query()->where('workspace_id', $workspace->id)->where('user_id', $before->user_id)->where('dedupe_key', "writer.awarded:$award->id:$before->user_id")->delete());
        }
        $this->activity->log(ActivityEvent::WriterAwarded, $workspace, $actor, User::query()->find($writerId), ['name' => $row['name'], 'month' => $month->format('Y-m')]);
        $this->notifier->send($workspace->id, [$writerId], 'writer.awarded', "You are writer of the month for {$month->format('F Y')}. Thank you for your work!", 'my-work', "$award->id:$writerId");

        return $award;
    }

    /** Months in which someone was writer of the month. @return list<string> */
    public static function awards(Workspace $workspace, int $writerId): array
    {
        return WriterAward::query()->where('workspace_id', $workspace->id)->where('user_id', $writerId)->latest('month')->limit(12)->get()->map(fn (WriterAward $award) => $award->month->format('Y-m'))->all();
    }

    /** @return list<array{id: int, name: string, points: ?int, score: ?int, words: int, pieces: int, on_time: ?int, clicks: ?int, keywords: ?int}> best first; without a score there are no points */
    private function rank(Workspace $workspace, iterable $writers, CarbonImmutable $month): array
    {
        $writers = collect($writers);
        $stats = $this->writers->stats($workspace, $writers->pluck('id'), $month, $month->endOfMonth());
        // Totals only, over all of the writer's work in the workspace.
        $live = DatabaseContext::forWorkspace($workspace, function () use ($workspace, $writers, $month) {
            $pieces = Article::query()->whereBelongsTo($workspace)->whereIn('assigned_writer_id', $writers->pluck('id'))->where('stage', ArticleStage::Published)->whereNotNull('published_url')
                ->whereBetween('published_at', [$month->endOfMonth()->subMonths(self::LIVE_MONTHS)->utc(), $month->endOfMonth()->utc()])->get(['id', 'client_id', 'assigned_writer_id', 'primary_keyword', 'secondary_keywords', 'published_url', 'published_at']);
            $figures = $this->figures->forPieces($pieces);

            return $pieces->groupBy('assigned_writer_id')->map(function ($group) use ($figures) {
                $of = fn (string $field) => $group->map(fn (Article $piece) => $figures[$piece->id][$field] ?? null)->filter(fn ($value) => $value !== null);

                // Per piece, so a writer with many live pieces has no head start.
                return ['clicks' => ($clicks = $of('clicks'))->isEmpty() ? null : (int) round($clicks->avg()), 'keywords' => ($top = $of('top_10'))->isEmpty() ? null : (int) $top->sum()];
            });
        });
        $most = max(1, (int) collect($stats)->max('words'));
        $best = max(1, (int) $live->max('clicks'));

        return $writers->map(function (User $writer) use ($stats, $live, $most, $best) {
            $row = $stats[$writer->id] ?? ['pieces' => 0, 'words' => 0, 'score' => null, 'on_time' => null];
            $results = $live[$writer->id] ?? ['clicks' => null, 'keywords' => null];
            // A figure nobody measured does not count for or against the writer.
            $parts = array_filter([$row['score'], 100 * $row['words'] / $most, $row['on_time'], $results['clicks'] === null ? null : 100 * $results['clicks'] / $best], fn ($part) => $part !== null);

            return ['id' => $writer->id, 'name' => $writer->name, 'points' => $row['score'] === null ? null : (int) round(array_sum($parts) / count($parts)), ...Arr::only($row, ['score', 'words', 'pieces', 'on_time']), ...$results];
        })->sortBy([['points', 'desc'], ['score', 'desc'], ['name', 'asc']])->values()->all();
    }

    /** A finished month. This month is still open, so it has no winner. */
    private function month(Workspace $workspace, ?string $month): CarbonImmutable
    {
        $latest = $this->latest($workspace);
        $chosen = $month ? CarbonImmutable::createFromFormat('!Y-m', $month, $latest->timezone) : $latest;
        if ($chosen->gt($latest)) {
            throw ValidationException::withMessages(['month' => 'Choose a month that has ended.']);
        }

        return $chosen;
    }

    private function latest(Workspace $workspace): CarbonImmutable
    {
        return CarbonImmutable::now($this->dates->workspaceBusinessPreferences($workspace)['timezone'])->startOfMonth()->subMonth();
    }
}
