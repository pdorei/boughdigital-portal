<?php

namespace App\Services\Money;

use App\Enums\ArticleStage;
use App\Enums\BillingModel;
use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Article;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Models\Workspace;
use App\Models\XeroRecord;

/** What somebody should look at before invoices go out. It only points things out and changes nothing. */
class InvoiceChecks
{
    public function __construct(private InvoiceService $invoices, private InvoiceDetails $details, private FxService $fx) {}

    /** @return list<array{ok: bool, text: string}> */
    public function run(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('money.invoices.view', $workspace), 403);
        $terms = $user->hasPermission('commercial.terms.view', $workspace);

        return [...$this->numbers($workspace), ...$terms ? [...$this->retainers($workspace), ...$this->unbilled($workspace)] : [], ...$this->details($workspace), ...$this->rates($workspace)];
    }

    private function numbers(Workspace $workspace): array
    {
        // The portal never gives a number twice, but the same number can be typed in Xero.
        $ours = Invoice::query()->whereBelongsTo($workspace)->where('status', '!=', InvoiceStatus::Void)->with('client:id,name')->get(['id', 'client_id', 'number', 'subtotal', 'xero_id'])->keyBy('number');
        $double = XeroRecord::query()->whereBelongsTo($workspace)->where('kind', 'income')->whereIn('number', $ours->keys())->get()->filter(fn (XeroRecord $row) => $ours[$row->number]->xero_id !== $row->xero_id);

        return $double->isEmpty() ? [['ok' => true, 'text' => 'No invoice number is used twice.']]
            : $double->map(fn (XeroRecord $row) => ['ok' => false, 'text' => "Number $row->number is used here for {$ours[$row->number]->client->name} and in Xero for {$row->contact}. It counts once in the income."])->values()->all();
    }

    private function retainers(Workspace $workspace): array
    {
        $from = $this->invoices->today($workspace)->startOfMonth()->subMonths(2);
        $double = Invoice::query()->whereBelongsTo($workspace)->where('status', '!=', InvoiceStatus::Void)->where('issue_date', '>=', $from->toDateString())
            ->whereHas('client.commercial', fn ($query) => $query->where('billing_model', BillingModel::Retainer))->with('client:id,name')->get()
            ->groupBy(fn (Invoice $invoice) => "$invoice->client_id {$invoice->issue_date->format('Y-m')}")->filter(fn ($rows) => $rows->count() > 1);

        return $double->isEmpty() ? [['ok' => true, 'text' => 'No client on a retainer has two invoices in one month.']]
            : $double->map(fn ($rows) => ['ok' => false, 'text' => "{$rows->first()->client->name} has {$rows->count()} invoices in {$rows->first()->issue_date->format('F Y')}: number {$rows->pluck('number')->implode(', ')}. Check that each one is meant."])->values()->all();
    }

    private function unbilled(Workspace $workspace): array
    {
        $month = $this->invoices->today($workspace)->startOfMonth();
        $missing = Article::query()->whereBelongsTo($workspace)->whereIn('stage', ArticleStage::done())->where('client_approved_at', '>=', $month->subMonths(3))->where('client_approved_at', '<', $month)
            ->whereHas('client.commercial', fn ($query) => $query->where('billing_model', BillingModel::PayPerPiece))
            ->whereNotIn('id', InvoiceLine::query()->whereNotNull('article_id')->whereHas('invoice', fn ($query) => $query->where('status', '!=', InvoiceStatus::Void))->select('article_id'))
            ->with('client:id,name')->get(['id', 'client_id'])->groupBy('client_id');

        return $missing->isEmpty() ? [['ok' => true, 'text' => 'Every piece approved in the last three months is invoiced.']]
            : $missing->map(fn ($pieces) => ['ok' => false, 'text' => "{$pieces->first()->client->name} approved {$pieces->count()} ".($pieces->count() === 1 ? 'piece' : 'pieces').' before this month without an invoice.'])->values()->all();
    }

    private function details(Workspace $workspace): array
    {
        $missing = array_keys(array_filter(['business number' => 'business_number', 'postal address' => 'address', 'bank details' => 'bank_details'], fn ($field) => blank($this->details->for($workspace)[$field])));

        return $missing ? [['ok' => false, 'text' => 'Invoices do not show the '.implode(', ', $missing).' yet. Add them under Invoice details.']] : [];
    }

    private function rates(Workspace $workspace): array
    {
        $drafts = Invoice::query()->whereBelongsTo($workspace)->where('status', InvoiceStatus::Draft)->where('currency', '!=', Currency::Aud)->get(['currency', 'issue_date'])
            // The rate of a coming week cannot be known yet.
            ->filter(fn (Invoice $invoice) => $invoice->issue_date->copy()->startOfWeek()->lte(now()) && ! $this->fx->forDate($invoice->currency, $invoice->issue_date));

        return $drafts->unique(fn (Invoice $invoice) => $invoice->currency->value)->map(fn (Invoice $invoice) => ['ok' => false, 'text' => "A draft in {$invoice->currency->value} cannot be issued: there is no exchange rate for its week."])->values()->all();
    }
}
