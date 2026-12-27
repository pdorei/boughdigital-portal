<?php

namespace App\Services\Reporting;

use App\Enums\ArticleStage;
use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\WriterInvoiceStatus;
use App\Models\AiRun;
use App\Models\Article;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterInvoice;
use App\Models\WriterProfile;
use App\Services\Delivery\ActionPlanService;
use App\Services\Money\CostService;
use App\Services\Money\FxService;
use App\Services\Money\XeroLedger;
use App\Services\People\WriterService;
use Carbon\CarbonImmutable;

/** The Admin overview. A figure whose source has no records is null and shown as unavailable. */
class AgencyDashboardService
{
    public function __construct(private WriterService $writers, private ActionPlanService $plans, private FxService $fx) {}

    public function show(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('reporting.agency.view', $workspace), 403);
        $today = $this->plans->today($workspace);
        $now = CarbonImmutable::now($today->getTimezone());
        $month = $today->startOfMonth();
        $pieces = fn (CarbonImmutable $from, CarbonImmutable $to) => Article::query()->whereBelongsTo($workspace)->whereIn('stage', ArticleStage::done())->where('client_approved_at', '>=', $from->utc())->where('client_approved_at', '<', $to->utc())->count();
        $elapsed = $month->diffInSeconds($now);
        $previousMonth = $month->subMonthNoOverflow();
        $won = fn (CarbonImmutable $from, CarbonImmutable $to) => Lead::query()->whereBelongsTo($workspace)->where('won_at', '>=', $from->utc())->where('won_at', '<', $to->utc());

        return [
            'pieces' => [
                'today' => ['value' => $pieces($today, $today->addDay()), 'previous' => $pieces($today->subDay(), $today)],
                'week' => ['value' => $pieces($now->subDays(7), $now), 'previous' => $pieces($now->subDays(14), $now->subDays(7))],
                // The same point of last month, so a part month is not compared with a full one.
                'month' => ['value' => $pieces($month, $now), 'previous' => $pieces($previousMonth, $previousMonth->addSeconds($elapsed)->min($month))],
            ],
            'sales' => ['count' => $won($month, $now)->count(), 'value' => round((float) $won($month, $now)->sum('monthly_value'), 2), 'unvalued' => $won($month, $now)->whereNull('monthly_value')->count()],
            'finance' => $user->hasPermission('money.revenue.view', $workspace) ? $this->finance($workspace, $today) : null,
            'writers' => $this->output($workspace, $user, $today, $now),
        ];
    }

    /** Output of every writer this month; the page compares any two of them without another request. */
    private function output(Workspace $workspace, User $user, CarbonImmutable $today, CarbonImmutable $now): array
    {
        $writers = $this->writers->writers($workspace)->orderBy('name')->get();
        $stats = $this->writers->stats($workspace, $writers->pluck('id'), $today->startOfMonth(), $now);
        $costs = $user->hasPermission('money.writer_invoices.view', $workspace);
        $hours = WriterProfile::query()->whereBelongsTo($workspace)->pluck('hours_per_week', 'user_id');

        return $writers->map(function (User $writer) use ($stats, $costs, $hours) {
            $row = $stats[$writer->id] ?? ['pieces' => 0, 'words' => 0, 'cost' => 0.0, 'score' => null, 'on_time' => null];
            $cost = $costs ? $row['cost'] : null;

            return ['id' => $writer->id, 'name' => $writer->name, 'hours' => $hours[$writer->id] ?? null, ...$row, 'cost' => $cost, 'cost_per_word' => $cost !== null && $row['words'] ? round($cost / $row['words'], 4) : null, 'cost_per_piece' => $cost !== null && $row['pieces'] ? round($cost / $row['pieces'], 2) : null];
        })->all();
    }

    private function finance(Workspace $workspace, CarbonImmutable $today): array
    {
        $income = Invoice::query()->whereBelongsTo($workspace)->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid])->whereYear('issue_date', $today->year)->toBase()
            ->selectRaw('extract(month from issue_date)::int as month, sum(subtotal * rate_to_aud) as total')->groupBy('month')->pluck('total', 'month');
        $writerIds = Article::query()->whereBelongsTo($workspace)->whereNotNull('assigned_writer_id')->whereNotNull('client_approved_at')->distinct()->pluck('assigned_writer_id');
        $complete = true;
        $other = CostService::byMonth($workspace, $today->year);
        $fromXero = XeroLedger::byMonth($workspace, 'income', $today->year);
        // What was approved for payment counts before what the portal worked out.
        $approved = WriterInvoice::query()->whereBelongsTo($workspace)->where('status', WriterInvoiceStatus::Approved)->whereYear('month', $today->year)->get()->groupBy(fn ($row) => $row->month->month)->map(fn ($rows) => $rows->pluck('uploaded_amount', 'user_id'));
        $months = array_map(function (int $number) use ($workspace, $today, $income, $writerIds, $other, $fromXero, $approved, &$complete) {
            $start = $today->startOfYear()->addMonths($number - 1);
            if ($start->gt($today)) {
                return ['month' => $number, 'income' => null, 'costs' => null];
            }
            $costs = $other[$number] ?? 0.0;
            foreach ($this->writers->stats($workspace, $writerIds, $start, $start->addMonth()->subSecond()) as $writer => $row) {
                $cost = $approved[$number][$writer] ?? $row['cost'];
                $complete = $complete && $cost !== null;
                $costs += (float) $cost;
            }

            return ['month' => $number, 'income' => round((float) ($income[$number] ?? 0) + ($fromXero[$number] ?? 0), 2), 'costs' => round($costs, 2)];
        }, range(1, 12));

        $earned = round(collect($months)->sum('income'), 2);
        $margin = round($earned - collect($months)->sum('costs'), 2);

        return ['year' => $today->year, 'months' => $months, 'margin' => $complete && $earned > 0 ? ['amount' => $margin, 'percent' => round($margin * 100 / $earned, 1)] : null, 'available' => $income->isNotEmpty() || $fromXero || collect($months)->sum('costs') > 0, 'costs_complete' => $complete,
            'note' => 'In AUD without GST. Income is issued invoices, and invoices that only exist in Xero. Costs are writer pay, the costs entered under Accounting and other bills in Xero. Writer pay is the approved invoice, or else what the portal worked out.'];
    }

    public function aiCosts(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('reporting.ai_costs.view', $workspace), 403);

        $rates = [];
        // Claude is paid in US dollars; each week is converted at its own rate.
        $weeks = AiRun::query()->where('ai_runs.workspace_id', $workspace->id)->where('ai_runs.created_at', '>=', now()->startOfMonth())->leftJoin('clients', 'clients.id', '=', 'ai_runs.client_id')->toBase()
            ->selectRaw("clients.name as client, date_trunc('week', ai_runs.created_at)::date as week, count(*) as runs, sum(input_tokens + output_tokens) as tokens, sum(cost_usd) as cost")->groupBy('clients.id', 'clients.name', 'week')->get();

        return $weeks->groupBy('client')->map(function ($rows, $client) use (&$rates) {
            $aud = 0.0;
            foreach ($rows as $row) {
                $rates[$row->week] ??= $this->fx->forDate(Currency::Usd, CarbonImmutable::parse($row->week))['rate'] ?? false;
                $aud = $aud === null || ($rates[$row->week] === false && (float) $row->cost > 0) ? null : $aud + (float) $row->cost * (float) $rates[$row->week];
            }

            return ['client' => $client ?: 'No client', 'runs' => (int) $rows->sum('runs'), 'tokens' => (int) $rows->sum('tokens'), 'cost_usd' => round((float) $rows->sum('cost'), 4), 'cost_aud' => $aud === null ? null : round($aud, 4)];
        })->sortByDesc('cost_usd')->values()->all();
    }
}
