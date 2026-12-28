<?php

namespace App\Services\Workspaces;

use App\Enums\ArticleScoreType;
use App\Enums\ArticleStage;
use App\Enums\ClientStatus;
use App\Enums\LeadStatus;
use App\Models\Article;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadProposal;
use App\Models\OutreachSend;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterProfile;
use App\Services\Delivery\ActionPlanService;
use App\Services\People\WriterService;
use App\Services\Reporting\SatisfactionService;
use App\Services\Sales\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** The figures a Team Leader and the sales team start their day with. */
class TeamOverviewService
{
    public function __construct(private ActionPlanService $plans, private WriterService $writers, private OutreachService $outreach, private SatisfactionService $satisfaction) {}

    /** The person's own clients this month and what each writer has on for them. */
    public function team(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('delivery.workflow.manage', $workspace) && $user->hasPermission('people.writers.view', $workspace), 403);
        $today = $this->plans->today($workspace);
        $clients = Client::query()->visibleTo($user, $workspace)->where('status', ClientStatus::Active)->orderBy('name')->get();
        $pieces = Article::query()->whereBelongsTo($workspace)->whereIn('client_id', $clients->modelKeys())->whereNotNull('stage')->get(['id', 'client_id', 'assigned_writer_id', 'stage', 'due_date', 'title']);
        $open = $pieces->reject(fn (Article $piece) => $piece->stage->isDone());
        $late = fn (Article $piece) => $piece->due_date && $piece->due_date->toDateString() < $today->toDateString();
        $writing = $open->filter(fn (Article $piece) => $piece->assigned_writer_id && in_array($piece->stage, ArticleStage::writerEditable(), true))->groupBy('assigned_writer_id');
        $weekEnd = $today->endOfWeek()->toDateString();
        $writers = $this->writers->visible($workspace, $user);
        $planned = $this->writers->plannedHours($workspace, $writers->modelKeys());
        $quality = $this->writers->stats($workspace, $writers->modelKeys(), now()->subDays(90)->toImmutable(), now()->toImmutable());
        $hours = WriterProfile::query()->whereBelongsTo($workspace)->whereIn('user_id', $writers->modelKeys())->pluck('hours_per_week', 'user_id');
        $satisfied = $user->hasPermission('reporting.satisfaction.view', $workspace);

        return [
            'clients' => $clients->map(fn (Client $client) => [
                'id' => $client->id, 'name' => $client->name, 'slug' => $client->slug, 'words' => $this->plans->words($client, $today),
                'open' => $open->where('client_id', $client->id)->count(), 'late' => $open->where('client_id', $client->id)->filter($late)->count(),
                ...$satisfied ? ['satisfaction' => $this->satisfaction->score($client)['score']] : [],
            ])->sortByDesc('late')->values(),
            'reviews' => $this->reviews($workspace, $user, $clients),
            'writers' => $writers->map(fn (User $writer) => [
                'id' => $writer->id, 'name' => $writer->name, 'open' => $writing->get($writer->id)?->count() ?? 0, 'late' => $writing->get($writer->id)?->filter($late)->count() ?? 0,
                'this_week' => $writing->get($writer->id)?->filter(fn (Article $piece) => $piece->due_date && $piece->due_date->toDateString() <= $weekEnd)->count() ?? 0,
                'score' => $quality[$writer->id]['score'] ?? null, 'hours' => $hours[$writer->id] ?? null, 'planned_hours' => (int) round($planned[$writer->id] ?? 0),
            ])->sortByDesc('open')->values(),
        ];
    }

    /** Every piece that waits for this Team Leader, the newest first, with what the AI check made of it. */
    private function reviews(Workspace $workspace, User $user, Collection $clients): Collection
    {
        $scores = $user->hasPermission('delivery.scores.view', $workspace);

        return Article::query()->whereBelongsTo($workspace)->whereIn('client_id', $clients->modelKeys())->where('stage', ArticleStage::TlEdit)
            ->with(['client:id,name', 'writer:id,name', 'transitions' => fn ($q) => $q->where('to_stage', ArticleStage::TlEdit)->latest('id'), 'scores' => fn ($q) => $q->where('score_type', ArticleScoreType::Ai)->latest('id')])->get()
            ->map(fn (Article $piece) => [
                'id' => $piece->id, 'title' => $piece->title, 'client' => $piece->client->name, 'writer' => $piece->writer?->name, 'due' => $piece->due_date?->toDateString(),
                'sent_at' => ($sent = $piece->transitions->first()?->created_at)?->toISOString(), 'is_new' => (bool) $sent?->gte(now()->subDay()),
                ...$scores ? ['ai_score' => ($score = $piece->scores->first())?->overall_score, 'ai_score_current' => $score?->article_revision === $piece->revision] : [],
            ])->sortByDesc('sent_at')->values()->toBase();
    }

    public function sales(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('sales.leads.view', $workspace), 403);
        $today = $this->plans->today($workspace);
        $week = CarbonImmutable::parse($today->subDays(6)->toDateString(), $today->getTimezone())->utc();
        $month = CarbonImmutable::parse($today->startOfMonth()->toDateString(), $today->getTimezone())->utc();
        $counts = Lead::query()->whereBelongsTo($workspace)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $sends = OutreachSend::query()->whereBelongsTo($workspace);
        // Someone who replied was also sent something: each step counts everyone who got at least that far.
        $steps = [LeadStatus::Sent, LeadStatus::Opened, LeadStatus::Replied, LeadStatus::Meeting, LeadStatus::Won];

        return [
            'sent_today' => (clone $sends)->whereDate('send_date', $today->toDateString())->reallySent()->count(),
            'simulated_today' => (clone $sends)->whereDate('send_date', $today->toDateString())->where('delivery', 'simulated')->count(),
            'daily_limit' => $this->outreach->limit($workspace, $today),
            'paused' => $this->outreach->settings($workspace)['paused'] !== null,
            'queued' => (clone $sends)->whereIn('status', ['queued', 'scheduled'])->count(),
            'replies' => LeadMessage::query()->whereBelongsTo($workspace)->where('direction', 'in')->where('created_at', '>=', $week)->distinct()->count('lead_id'),
            'meetings' => (int) ($counts[LeadStatus::Meeting->value] ?? 0),
            'replies_before' => LeadMessage::query()->whereBelongsTo($workspace)->where('direction', 'in')->whereBetween('created_at', [$week->subDays(7), $week])->distinct()->count('lead_id'),
            'meetings_month' => Lead::query()->whereBelongsTo($workspace)->where('meeting_at', '>=', $month)->count(),
            'next_send' => ($next = (clone $sends)->where('status', 'scheduled')->min('scheduled_at')) ? CarbonImmutable::parse($next, 'UTC')->toISOString() : null,
            'proposals_waiting' => Lead::query()->whereBelongsTo($workspace)->whereIn('status', [LeadStatus::Queued, LeadStatus::ProposalReady])->count(),
            'waiting_leads' => Lead::query()->whereBelongsTo($workspace)->where(fn ($q) => $q->whereIn('status', [LeadStatus::Replied, LeadStatus::ProposalReady])->orWhereHas('sends', fn ($q) => $q->where('status', 'draft')))
                ->with(['messages' => fn ($q) => $q->where('direction', 'in')->latest('id')->limit(1)])->withExists(['sends as has_draft' => fn ($q) => $q->where('status', 'draft')])
                ->orderByRaw("case status when 'replied' then 0 else 1 end")->latest('updated_at')->limit(10)->get()
                ->map(fn (Lead $lead) => ['id' => $lead->id, 'company' => $lead->company, 'status' => $lead->status->value, 'status_label' => $lead->status->label(), 'last' => $lead->messages->first() ? Str::limit(Str::squish($lead->messages->first()->body), 120) : null, 'has_draft' => (bool) $lead->has_draft]),
            'month' => [
                ['label' => 'Leads found', 'count' => Lead::query()->whereBelongsTo($workspace)->where('created_at', '>=', $month)->count()],
                ['label' => 'Proposals written', 'count' => LeadProposal::query()->whereBelongsTo($workspace)->whereNotNull('content')->where('created_at', '>=', $month)->count()],
                ['label' => 'Leads emailed', 'count' => (clone $sends)->reallySent()->where('sent_at', '>=', $month)->distinct()->count('lead_id')],
                ['label' => 'Opened', 'count' => LeadProposal::query()->whereBelongsTo($workspace)->where('first_viewed_at', '>=', $month)->count()],
                ['label' => 'Replied', 'count' => LeadMessage::query()->whereBelongsTo($workspace)->where('direction', 'in')->where('created_at', '>=', $month)->distinct()->count('lead_id')],
                ['label' => 'Meetings', 'count' => Lead::query()->whereBelongsTo($workspace)->where('meeting_at', '>=', $month)->count()],
                ['label' => 'Won', 'count' => Lead::query()->whereBelongsTo($workspace)->where('won_at', '>=', $month)->count()],
            ],
            'waiting' => ['replied' => (int) ($counts[LeadStatus::Replied->value] ?? 0), 'proposals' => (int) ($counts[LeadStatus::ProposalReady->value] ?? 0)],
            'funnel' => [
                ['label' => 'Leads', 'count' => (int) $counts->sum()],
                ...array_map(fn (LeadStatus $status, int $index) => ['label' => $status->label(), 'count' => (int) array_sum(array_map(fn (LeadStatus $later) => $counts[$later->value] ?? 0, array_slice($steps, $index)))], $steps, array_keys($steps)),
            ],
            'lost' => (int) ($counts[LeadStatus::Lost->value] ?? 0),
        ];
    }
}
