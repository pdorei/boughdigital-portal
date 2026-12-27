<?php

namespace App\Services\Clients;

use App\Enums\ArticleStage;
use App\Enums\TaskStatus;
use App\Models\Article;
use App\Models\Client;
use App\Models\Task;
use App\Models\User;
use App\Services\Content\ContentCalendarService;
use App\Services\Delivery\ActionPlanService;
use App\Services\Reporting\PerformanceService;

/** The state of one client in a few figures. Each part needs its own permission and is left out without it. No money. */
class ClientOverview
{
    public function __construct(private ActionPlanService $plans, private ContentCalendarService $calendar, private PerformanceService $performance) {}

    public function show(Client $client, User $user): array
    {
        abort_unless($user->can('view', $client), 403);
        $sees = fn (string $permission) => $user->hasPermission($permission, $client->workspace_id);
        $today = $this->plans->today($client->workspace);
        $month = $today->startOfMonth();
        $client->loadMissing(['teamLeader:id,name', 'leadWriter:id,name']);

        return [
            'status' => $client->status->value, 'team_leader' => $client->teamLeader?->name, 'lead_writer' => $client->leadWriter?->name, 'words_a_month' => $client->monthly_word_allowance,
            ...$sees('delivery.articles.view') ? [
                'pieces_by_stage' => (object) $client->articles()->whereNotNull('stage')->toBase()->selectRaw('stage, count(*) as total')->groupBy('stage')->pluck('total', 'stage')->all(),
                'words_approved_this_month' => (int) Article::query()->where('client_id', $client->id)->whereIn('stage', ArticleStage::done())->whereBetween('client_approved_at', [$month->utc(), $month->endOfMonth()->utc()])->sum('word_count'),
            ] : [],
            ...$sees('operations.tasks.view') ? ['open_tasks' => Task::query()->visibleTo($user, $client->workspace)->where('client_id', $client->id)->where('status', '!=', TaskStatus::Completed)->count()] : [],
            ...$sees('delivery.calendar.view') ? ['next_entries' => collect($this->calendar->list($client, $user, ['from' => $today->toDateString(), 'per_page' => 5])->items())
                ->map(fn ($entry) => ['id' => $entry->id, 'title' => $entry->title, 'date' => ($entry->publish_date ?? $entry->due_date)?->toDateString(), 'status' => $entry->status->value])->all()] : [],
            ...$sees('reporting.performance.view') ? ['keywords' => $this->performance->dashboard($client, forAi: true)['totals']] : [],
        ];
    }
}
