<?php

namespace App\Services\Reporting;

use App\Enums\ArticleStage;
use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\AiRun;
use App\Models\Article;
use App\Models\Client;
use App\Models\CostEntry;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Delivery\PiecePerformance;
use App\Services\Money\FxService;
use App\Services\People\WriterService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * What a client's content has cost and returned. Cost is what the client was
 * invoiced without GST; the return is each enquiry times the value agreed with
 * the client. It holds prices, so it is only for people who may see both.
 */
class ContentReturnService
{
    public function __construct(private FxService $fx, private PiecePerformance $performance, private PerformanceService $figures) {}

    /** Rows on the screen. The totals are of every piece. */
    private const SHOWN = 300;

    /**
     * Null when this person may not see it.
     *
     * @return array{currency: string, enquiry_value: ?float, rate_missing: bool, enquiries: int, cost: float, returned: ?float, ratio: ?float, payback_month: ?int, pieces: array<string, mixed>, since: ?string, other_currencies: bool}|null
     */
    public function for(Client $client, User $user): ?array
    {
        if (! $user->hasPermission('commercial.terms.view', $client->workspace_id) || ! $user->hasPermission('money.invoices.view', $client->workspace_id) || ! $user->can('view', $client)) {
            return null;
        }
        $terms = $client->commercial;
        // Everything in AUD: invoices at the rate they were issued with, the value of an enquiry at this week's rate.
        $rate = $terms?->enquiry_value === null ? null : $this->fx->forDate($terms->currency, now());
        $value = $rate ? round((float) $terms->enquiry_value * $rate['rate'], 2) : null;
        $all = Invoice::query()->whereBelongsTo($client)->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid])->orderBy('issue_date')->get(['issue_date', 'currency', 'subtotal', 'rate_to_aud'])
            ->each(fn (Invoice $invoice) => $invoice->aud = $invoice->currency === Currency::Aud ? (float) $invoice->subtotal : ($invoice->rate_to_aud === null ? null : round((float) $invoice->subtotal * (float) $invoice->rate_to_aud, 2)));
        // An amount without its rate cannot be counted.
        $invoices = $all->whereNotNull('aud');
        $start = $invoices->first()?->issue_date->copy()->startOfMonth();
        // Enquiries from before the first invoice cannot come from this content.
        $enquiries = $start ? collect($this->figures->daily($client, $start->toDateString())['enquiries'] ?? [])->map(fn (array $row) => ['date' => Carbon::parse($row['date']), 'value' => $row['value']]) : collect();
        $cost = round((float) $invoices->sum('aud'), 2);
        $count = (int) $enquiries->sum('value');
        $returned = $value === null || $enquiries->isEmpty() ? null : round($count * $value, 2);

        return [
            'currency' => Currency::Aud->value, 'enquiry_value' => $value, 'rate_missing' => $terms?->enquiry_value !== null && ! $rate, 'enquiries' => $count, 'cost' => $cost, 'returned' => $returned,
            'ratio' => $returned !== null && $cost > 0 ? round($returned / $cost, 1) : null,
            'payback_month' => $returned !== null && $cost > 0 ? $this->payback($start, $invoices, $enquiries, $value) : null,
            'pieces' => $this->pieces($client, $user, $value),
            'since' => $start?->toDateString(), 'other_currencies' => $all->count() !== $invoices->count(),
        ];
    }

    /**
     * What each finished piece cost to make and what its page is estimated to have returned. Costs and enquiries are
     * recorded; the return is an estimate, because the value of an enquiry is an average agreed with the client.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    private function pieces(Client $client, User $user, ?float $value): array
    {
        $sees = fn (string $permission) => $user->hasPermission($permission, $client->workspace_id);
        $articles = $client->articles()->whereIn('stage', ArticleStage::done())->latest('client_approved_at')->latest('id')->get();
        $results = $this->performance->forPieces($articles);
        $ai = $sees('reporting.ai_costs.view') ? $this->aiCosts($articles->modelKeys()) : null;
        $entries = $sees('money.revenue.view') ? CostEntry::query()->whereBelongsTo($client)->get(['article_id', 'amount_aud']) : null;
        $pays = $sees('money.writer_invoices.view');

        $rows = $articles->map(function (Article $article) use ($results, $ai, $entries, $pays, $value) {
            $writer = $pays && $article->writer_rate !== null ? WriterService::amount($article) : null;
            $claude = $ai === null ? null : (array_key_exists($article->id, $ai) ? $ai[$article->id] : 0.0);
            $other = $entries === null ? null : round((float) $entries->where('article_id', $article->id)->sum('amount_aud'), 2);
            $cost = round((float) $writer + (float) $claude + (float) $other, 2);
            $result = $results[$article->id] ?? null;
            $enquiries = $result['enquiries'] ?? null;
            $returned = $value === null || $enquiries === null ? null : round($enquiries * $value, 2);
            $months = array_map(fn (array $month) => [...Arr::only($month, ['month', 'enquiries']), 'returned' => $value === null || $month['enquiries'] === null ? null : round($month['enquiries'] * $value, 2)], $result['months'] ?? []);

            $missing = array_keys(array_filter(['writer pay' => $writer === null, 'AI cost' => $claude === null, 'other costs' => $other === null]));
            // Against part of the cost, a ratio would look far too good.
            $complete = $missing === [];

            return [
                'id' => $article->id, 'title' => $article->title, 'published_at' => $article->published_at?->toDateString(),
                'writer_cost' => $writer, 'ai_cost' => $claude, 'other_cost' => $other, 'cost' => $cost,
                // Said out loud, so a cost that is not known is never read as zero.
                'missing' => $missing,
                'enquiries' => $enquiries, 'returned' => $returned, 'ratio' => $complete && $returned !== null && $cost > 0 ? round($returned / $cost, 1) : null,
                'payback_month' => $complete && $cost > 0 ? $this->paidBack($months, $cost) : null, 'months' => $months,
            ];
        });
        $sum = fn (string $field) => $rows->whereNotNull($field)->isEmpty() ? null : round((float) $rows->sum($field), 2);
        $shared = $entries === null ? null : round((float) $entries->whereNull('article_id')->sum('amount_aud'), 2);
        $unfinished = $entries === null ? null : round((float) $entries->whereNotNull('article_id')->whereNotIn('article_id', $articles->modelKeys())->sum('amount_aud'), 2);
        $cost = round((float) $sum('cost') + (float) $shared + (float) $unfinished, 2);
        $incomplete = $rows->where('missing', '!=', [])->count();
        $returned = $sum('returned');

        return ['rows' => $rows->take(self::SHOWN)->values()->all(), 'totals' => [
            'pieces' => $rows->count(), 'writer_cost' => $sum('writer_cost'), 'ai_cost' => $sum('ai_cost'), 'other_cost' => $sum('other_cost'), 'shared_cost' => $shared, 'unfinished_cost' => $unfinished, 'cost' => $cost,
            'enquiries' => $rows->whereNotNull('enquiries')->isEmpty() ? null : (int) $rows->sum('enquiries'), 'returned' => $returned, 'ratio' => ! $incomplete && $returned !== null && $cost > 0 ? round($returned / $cost, 1) : null,
            'incomplete' => $incomplete,
        ]];
    }

    /** The month, counted from the first month with figures, in which the estimated return covers the cost. */
    private function paidBack(array $months, float $cost): ?int
    {
        $total = 0.0;
        foreach ($months as $month) {
            $total += (float) $month['returned'];
            if ($total >= $cost) {
                return (int) Carbon::parse($months[0]['month'].'-01')->diffInMonths(Carbon::parse($month['month'].'-01')) + 1;
            }
        }

        return null;
    }

    /** @return array<int, ?float> AUD by piece; null when the exchange rate of a week is not known. Runs from before pieces were recorded are not in it. */
    private function aiCosts(array $ids): array
    {
        $rates = $costs = [];
        $weeks = AiRun::query()->whereIn('article_id', $ids)->toBase()->selectRaw("article_id, date_trunc('week', created_at)::date as week, sum(cost_usd) as cost")->groupBy('article_id', 'week')->get();
        foreach ($weeks as $row) {
            $rates[$row->week] ??= $this->fx->forDate(Currency::Usd, CarbonImmutable::parse($row->week))['rate'] ?? false;
            $before = array_key_exists($row->article_id, $costs) ? $costs[$row->article_id] : 0.0;
            $costs[$row->article_id] = $before === null || ($rates[$row->week] === false && (float) $row->cost > 0) ? null : $before + (float) $row->cost * (float) $rates[$row->week];
        }

        return array_map(fn (?float $cost) => $cost === null ? null : round($cost, 2), $costs);
    }

    /** The first month, counted from the first invoice, in which the return so far covers the cost so far. */
    private function payback(Carbon $start, $invoices, $enquiries, float $value): ?int
    {
        $last = max($invoices->max('issue_date'), $enquiries->max('date'));
        for ($month = $start->copy(), $number = 1; $month <= $last; $month->addMonthNoOverflow(), $number++) {
            $end = $month->copy()->endOfMonth();
            if ($enquiries->where('date', '<=', $end)->sum('value') * $value >= $invoices->where('issue_date', '<=', $end)->sum('aud')) {
                return $number;
            }
        }

        return null;
    }
}
