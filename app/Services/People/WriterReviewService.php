<?php

namespace App\Services\People;

use App\Enums\ActivityEvent;
use App\Enums\DeliveryScoreCategory;
use App\Models\Article;
use App\Models\ArticleScore;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterProfile;
use App\Models\WriterStep;
use App\Services\Audit\ActivityLogger;
use App\Services\Notifications\PortalNotifier;
use App\Services\Platform\PortalDefaults;
use App\Support\Tenancy\DatabaseContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The quality process of framework 09. The portal compares scores, names a next step and prepares its text. A person
 * decides, sends it from their own mailbox or Slack, and marks it as sent. Nothing here reaches the writer by itself.
 */
class WriterReviewService
{
    /** Days in the average, and in the one before it. */
    public const PERIOD = 90;

    /** Below it a writer is in the "improvement needed" tier. */
    private const DEPENDABLE = 75;

    public function __construct(private WriterService $writers, private PortalNotifier $notifier, private ActivityLogger $activity) {}

    /** What a Team Leader or Admin sees about one writer. */
    public function show(Workspace $workspace, User $user, int $writerId): array
    {
        $writer = $this->writer($workspace, $user, $writerId);
        $decides = $user->hasPermission('people.writers.update', $workspace);
        $standing = $this->standing($workspace, collect([$writer]))[$writer->id];

        return [
            ...$standing,
            'kinds' => array_values(array_filter(array_map(fn (string $kind, array $text) => ['value' => $kind, 'label' => $text[0], 'admin' => $text[3]], array_keys(WriterMessages::TEXTS), WriterMessages::TEXTS), fn (array $kind) => $decides || ! $kind['admin'])),
            'pieces' => $this->pieces($workspace, $user, $writer)->map(fn (Article $piece) => ['value' => $piece->id, 'label' => "$piece->title ({$piece->client?->name})"])->values(),
            'steps' => WriterStep::query()->where('workspace_id', $workspace->id)->where('user_id', $writer->id)->with(['author:id,name', 'article:id,title'])->latest('id')->limit(50)->get()->map(fn (WriterStep $step) => $this->present($step, $user, $decides))->all(),
        ];
    }

    /** The next step for every writer this person may see. @return array<int, array> */
    public function overview(Workspace $workspace, User $user): array
    {
        return $this->standing($workspace, $this->writers->visible($workspace, $user));
    }

    /** The text of the framework with everything the portal knows filled in. Nothing is stored yet. */
    public function draft(Workspace $workspace, User $user, int $writerId, string $kind, ?int $articleId = null): array
    {
        $writer = $this->writer($workspace, $user, $writerId);
        $this->mayUse($workspace, $user, $kind);
        $piece = $articleId ? $this->pieces($workspace, $user, $writer)->find($articleId) ?? abort(404) : null;
        $standing = $this->standing($workspace, collect([$writer]))[$writer->id];
        $warned = WriterStep::query()->where('workspace_id', $workspace->id)->where('user_id', $writer->id)->whereIn('kind', ['single_article', 'score_drop'])->whereNotNull('sent_at')->latest('sent_at')->value('sent_at');

        return WriterMessages::fill($kind, [
            'NAME' => strtok($writer->name, ' '), 'YOUR NAME' => $user->name, 'CLIENT NAME' => $piece?->client?->name, 'CONTENT TYPE' => $piece?->content_type ? mb_strtolower($piece->content_type->label()) : null, 'CONTENT TITLE' => $piece ? "“{$piece->title}”" : null,
            'TIME PERIOD' => self::PERIOD.' days', 'PREVIOUS SCORE' => $standing['previous_score'], 'SCORE FOR TIME PERIOD' => $standing['score'],
            'DATE' => $kind === 'no_improvement' && $warned ? CarbonImmutable::parse($warned)->format('j F Y') : null,
        ]);
    }

    /** An internal note, or a message that is ready to be sent by a person. */
    public function add(Workspace $workspace, User $user, int $writerId, array $data): WriterStep
    {
        $writer = $this->writer($workspace, $user, $writerId);
        if ($data['kind'] !== 'note') {
            $this->mayUse($workspace, $user, $data['kind']);
        }
        if (! empty($data['article_id'])) {
            $this->pieces($workspace, $user, $writer)->find($data['article_id']) ?? abort(404);
        }
        $standing = $this->standing($workspace, collect([$writer]))[$writer->id];
        $step = WriterStep::query()->create([
            'workspace_id' => $workspace->id, 'user_id' => $writer->id, 'kind' => $data['kind'], 'article_id' => $data['article_id'] ?? null, 'note' => $data['note'] ?? null,
            ...$data['kind'] === 'note' ? [] : ['subject' => $data['subject'], 'message' => $data['message']],
            'score' => $standing['score'], 'previous_score' => $standing['previous_score'], 'created_by' => $user->id,
        ]);
        $this->activity->log(ActivityEvent::WriterStepAdded, $workspace, $user, $writer, ['name' => $writer->name, 'kind' => $step->kind]);

        return $step;
    }

    /** The person sent it. The portal only remembers that. */
    public function markSent(Workspace $workspace, User $user, int $writerId, int $stepId): WriterStep
    {
        $writer = $this->writer($workspace, $user, $writerId);
        $step = WriterStep::query()->where('workspace_id', $workspace->id)->where('user_id', $writer->id)->where('kind', '!=', 'note')->findOrFail($stepId);
        $this->mayUse($workspace, $user, $step->kind);
        if ($open = WriterMessages::open("$step->subject $step->message")) {
            throw ValidationException::withMessages(['message' => "Fill in $open first."]);
        }
        if (! $step->sent_at) {
            $step->update(['sent_at' => now(), 'sent_by' => $user->id]);
            $this->activity->log(ActivityEvent::WriterMessageSent, $workspace, $user, $writer, ['name' => $writer->name, 'kind' => $step->kind]);
        }

        return $step;
    }

    /** A message that was not sent yet can still be changed. */
    public function change(Workspace $workspace, User $user, int $writerId, int $stepId, array $data): WriterStep
    {
        $writer = $this->writer($workspace, $user, $writerId);
        $step = WriterStep::query()->where('workspace_id', $workspace->id)->where('user_id', $writer->id)->where('kind', '!=', 'note')->findOrFail($stepId);
        $this->mayUse($workspace, $user, $step->kind);
        if ($step->sent_at) {
            throw ValidationException::withMessages(['message' => 'This message was sent. Write a new one instead.']);
        }
        $step->update(['subject' => $data['subject'], 'message' => $data['message'], 'note' => $data['note'] ?? null]);

        return $step;
    }

    /** Tells the Team Leader and the Admins once a month about a fallen average or three months without work. */
    public function notice(Workspace $workspace): int
    {
        $told = 0;
        $writers = $this->writers->writers($workspace)->get();
        $leaders = WriterProfile::query()->where('workspace_id', $workspace->id)->pluck('team_leader_id', 'user_id');
        foreach ($this->standing($workspace, $writers) as $id => $standing) {
            if (! in_array($standing['step'], ['score_drop', 'no_work', 'no_improvement'], true)) {
                continue;
            }
            $name = $writers->find($id)->name;
            $text = match ($standing['step']) {
                'score_drop' => "The average score of $name fell from {$standing['previous_score']} to {$standing['score']}.",
                'no_work' => "$name had no work for three months.",
                default => "$name was sent feedback, and the average is still {$standing['score']}.",
            };
            $this->notifier->send($workspace->id, [$leaders[$id] ?? null, ...$this->notifier->managers($workspace->id)], 'writer.'.$standing['step'], "$text Choose the next step.", "writers?writer=$id", "$id:".now()->format('Y-m'));
            $told++;
        }

        return $told;
    }

    /**
     * Averages, tier and the step the framework recommends.
     *
     * @return array<int, array{score: ?int, previous_score: ?int, tier: ?string, scored: int, last_work: ?string, step: ?string, advice: string}>
     */
    private function standing(Workspace $workspace, Collection $writers): array
    {
        $ids = $writers->pluck('id');
        $now = CarbonImmutable::now();
        // Totals only, over all of the writer's work in the workspace.
        [$scores, $work] = DatabaseContext::forWorkspace($workspace, fn () => [
            ArticleScore::query()->where('article_scores.workspace_id', $workspace->id)->where('score_type', 'human')->whereNotNull('tier')->where('article_scores.created_at', '>=', $now->subYear())
                ->join('articles', 'articles.id', '=', 'article_scores.article_id')->whereIn('articles.assigned_writer_id', $ids)->orderBy('article_scores.id')
                ->toBase()->get(['article_scores.article_id', 'articles.assigned_writer_id as writer', 'article_scores.overall_score as score', 'article_scores.created_at as at'])
                // A piece that was scored again counts once, with its last score.
                ->keyBy('article_id')->groupBy('writer'),
            Article::query()->whereBelongsTo($workspace)->whereIn('assigned_writer_id', $ids)->whereNotNull('stage')->toBase()
                ->selectRaw("assigned_writer_id, max(coalesce(submitted_at, created_at)) as last_work, bool_or(stage in ('not_started', 'brief_ready', 'writing', 'submitted', 'ai_check', 'tl_edit', 'client_review', 'revisions')) as busy")->groupBy('assigned_writer_id')->get()->keyBy('assigned_writer_id'),
        ]);
        $warned = WriterStep::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $ids)->whereNotNull('sent_at')->whereIn('kind', ['single_article', 'score_drop'])->selectRaw('user_id, max(sent_at) as at')->groupBy('user_id')->toBase()->pluck('at', 'user_id');
        $average = fn (Collection $rows) => $rows->isEmpty() ? null : (int) round($rows->avg('score'));

        return $writers->mapWithKeys(function (User $writer) use ($scores, $work, $warned, $average, $now) {
            $rows = $scores[$writer->id] ?? collect();
            $recent = $rows->filter(fn ($row) => $row->at >= $now->subDays(self::PERIOD)->toDateTimeString());
            $before = $rows->filter(fn ($row) => $row->at < $now->subDays(self::PERIOD)->toDateTimeString() && $row->at >= $now->subDays(2 * self::PERIOD)->toDateTimeString());
            [$score, $previous] = [$average($recent), $average($before)];
            $last = $work[$writer->id] ?? null;
            $idle = $last && ! $last->busy && $last->last_work < $now->subMonths(3)->toDateTimeString();
            $since = ($at = $warned[$writer->id] ?? null) ? $average($rows->filter(fn ($row) => $row->at > $at)) : null;
            $step = match (true) {
                // The framework offers to stay in touch with writers above 75 only.
                $idle && $average($rows) !== null && $average($rows) > self::DEPENDABLE => 'no_work',
                $since !== null && $since < self::DEPENDABLE => 'no_improvement',
                $previous !== null && $score !== null && $previous - $score >= PortalDefaults::get('writer_score_drop') => 'score_drop',
                $score !== null && $score < self::DEPENDABLE && ! $at => 'single_article',
                default => null,
            };

            return [$writer->id => [
                'score' => $score, 'previous_score' => $previous, 'tier' => $score === null ? null : DeliveryScoreCategory::tier($score), 'scored' => $recent->count(), 'last_work' => $last ? CarbonImmutable::parse($last->last_work)->toISOString() : null, 'step' => $step,
                'advice' => match ($step) {
                    'no_work' => 'No work for three months, and good scores. Send a short check-in.',
                    'no_improvement' => 'The scores did not improve after the feedback. Talk to the writer. An Admin decides about a release.',
                    'score_drop' => 'The average fell. Ask what the writer needs to get back on track.',
                    'single_article' => $score < 60 ? 'Look at the history. This average calls for the message about one piece.' : 'Look at the history. If this is a one-off, consider the message about one piece.',
                    default => match (true) {
                        $score === null => 'No scores in the last '.self::PERIOD.' days.',
                        $score >= 90 => 'Send a short, positive note, and offer high-value work first.',
                        $score >= self::DEPENDABLE => 'No action needed. Say what would bring the writer to the top tier.',
                        default => 'Feedback was sent. Wait for the next scores.',
                    },
                },
            ]];
        })->all();
    }

    private function writer(Workspace $workspace, User $user, int $id): User
    {
        return $this->writers->visible($workspace, $user)->firstWhere('id', $id) ?? abort(404);
    }

    private function mayUse(Workspace $workspace, User $user, string $kind): void
    {
        abort_if(WriterMessages::TEXTS[$kind][3] && ! $user->hasPermission('people.writers.update', $workspace), 403, 'Only an Admin decides about a release.');
    }

    /** Pieces of the writer for clients this person may open. */
    private function pieces(Workspace $workspace, User $user, User $writer): Collection
    {
        return Article::query()->whereBelongsTo($workspace)->where('assigned_writer_id', $writer->id)->whereNotNull('submitted_at')->whereHas('client', fn ($client) => $client->visibleTo($user, $workspace))->with('client:id,name')->latest('submitted_at')->limit(30)->get(['id', 'client_id', 'title', 'content_type', 'workspace_id']);
    }

    private function present(WriterStep $step, User $user, bool $decides): array
    {
        return [
            'id' => $step->id, 'kind' => $step->kind, 'label' => WriterMessages::TEXTS[$step->kind][0] ?? 'Internal note', 'subject' => $step->subject, 'message' => $step->message, 'note' => $step->note, 'piece' => $step->article?->title,
            'by' => $step->author?->name, 'at' => $step->created_at?->toISOString(), 'sent_at' => $step->sent_at?->toISOString(),
            'open' => WriterMessages::open("$step->subject $step->message"), 'can_send' => $step->kind !== 'note' && ! $step->sent_at && ($decides || ! WriterMessages::TEXTS[$step->kind][3]),
        ];
    }
}
