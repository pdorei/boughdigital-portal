<?php

namespace App\Services\Clients;

use App\Enums\ArticleStage;
use App\Enums\BillingModel;
use App\Enums\ClientStatus;
use App\Enums\InvoiceStatus;
use App\Models\Article;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Delivery\ActionPlanService;
use App\Services\Money\FxService;
use App\Services\Reporting\SatisfactionService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Collection;

/** Work, money and satisfaction figures for the client list. Money is left out for people who may not see it. */
class ClientFiguresService
{
    public function __construct(private ActionPlanService $plans, private SatisfactionService $satisfaction, private FxService $fx) {}

    public function show(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('workspace.clients.view', $workspace), 403);
        $sees = fn (string $permission) => $user->hasPermission($permission, $workspace);
        $clients = Client::query()->visibleTo($user, $workspace)->with(['workspace'])->get();
        // How a client pays is part of the list for everyone who opens it; the amounts need their own permission.
        DatabaseContext::forWorkspace($workspace, fn () => $clients->load('commercial'));
        $runs = $sees('commercial.terms.view') || $sees('commercial.offers.view');
        $today = $this->plans->today($workspace);
        $month = $today->startOfMonth();

        $work = $sees('delivery.articles.view') ? Article::query()->whereIn('client_id', $clients->modelKeys())->whereIn('stage', ArticleStage::done())
            ->where('client_approved_at', '>=', $month->utc())->where('client_approved_at', '<', $month->addMonth()->utc())
            ->toBase()->selectRaw('client_id, count(*) as pieces, coalesce(sum(word_count), 0) as words')->groupBy('client_id')->get()->keyBy('client_id') : null;
        $issued = fn () => Invoice::query()->whereIn('client_id', $clients->modelKeys())->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid]);
        $billed = $sees('money.invoices.view') ? $issued()->toBase()->selectRaw('client_id, sum(subtotal * rate_to_aud) as total')->groupBy('client_id')->pluck('total', 'client_id') : null;
        // A few small queries for each client that is still worked for; archived clients have no current score.
        $scores = $sees('reporting.satisfaction.view') ? $clients->where('status', '!=', ClientStatus::Archived)->mapWithKeys(fn (Client $client) => [$client->id => $this->satisfaction->score($client)['score']]) : null;

        $summary = ['archived' => $clients->where('status', ClientStatus::Archived)->count()];
        if ($scores) {
            $known = $scores->filter(fn ($score) => $score !== null);
            $summary['satisfaction'] = $known->isEmpty() ? null : (int) round($known->avg());
        }
        if ($sees('commercial.terms.view') && $billed !== null) {
            $perPiece = $clients->filter(fn (Client $client) => $client->commercial?->billing_model === BillingModel::PayPerPiece)->modelKeys();
            $summary += ['per_piece' => round((float) $issued()->whereIn('client_id', $perPiece)->whereBetween('issue_date', [$month->toDateString(), $month->endOfMonth()->toDateString()])->toBase()->selectRaw('sum(subtotal * rate_to_aud) as total')->value('total'), 2), ...$this->retainers($clients, $today)];
        }

        return [
            'summary' => $summary,
            'clients' => (object) $clients->mapWithKeys(fn (Client $client) => [$client->id => [
                ...$work !== null ? ['pieces' => (int) ($work[$client->id]->pieces ?? 0), 'words' => (int) ($work[$client->id]->words ?? 0)] : [],
                ...$billed !== null ? ['billed' => round((float) ($billed[$client->id] ?? 0), 2)] : [],
                ...$scores !== null ? ['satisfaction' => $scores[$client->id] ?? null] : [],
                ...$runs ? ['billing' => $client->commercial?->billing_model->label()] : [],
            ]])->all(),
        ];
    }

    /** A retainer without an exchange rate is counted as missing instead of being guessed. */
    private function retainers(Collection $clients, $today): array
    {
        $total = 0.0;
        $missing = 0;
        foreach ($clients->where('status', ClientStatus::Active) as $client) {
            $terms = $client->commercial;
            if ($terms?->billing_model !== BillingModel::Retainer || ! $terms->retainer_fee) {
                continue;
            }
            $rate = $this->fx->forDate($terms->currency, $today);
            $rate ? $total += (float) $terms->retainer_fee * $rate['rate'] : $missing++;
        }

        return ['retainers' => round($total, 2), 'retainers_missing_rate' => $missing];
    }
}
