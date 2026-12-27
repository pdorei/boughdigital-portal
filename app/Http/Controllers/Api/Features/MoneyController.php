<?php

namespace App\Http\Controllers\Api\Features;

use App\Enums\Currency;
use App\Enums\PlatformIntegrationProvider;
use App\Models\Client;
use App\Models\CostEntry;
use App\Models\Invoice;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ServiceConnections;
use App\Services\Connectors\XeroService;
use App\Services\Money\CostService;
use App\Services\Money\FxService;
use App\Services\Money\InvoiceChecks;
use App\Services\Money\InvoiceDetails;
use App\Services\Money\InvoiceService;
use App\Services\Money\WriterPayService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class MoneyController extends FeatureController
{
    /** @var array<string, ?float> by currency and week */
    private array $rates = [];

    public function __construct(private InvoiceService $invoices, private WriterPayService $pay, private InvoiceDetails $invoiceDetails, private FxService $fx, private XeroService $xero, private ServiceConnections $connections) {}

    public function invoices(Request $request): JsonResponse
    {
        $space = $this->workspace();
        $user = $request->user();

        return $this->page($this->invoices->list($space, $user, $request->query()), $this->invoice(...), [
            'totals' => $this->invoices->totals($space, $user),
            'clients' => $this->clients($space, $user),
            'currencies' => Currency::options(), 'can_approve' => $user->hasPermission('money.payments.approve', $space), 'xero' => $this->connections->for(PlatformIntegrationProvider::Xero, $space->id) !== null,
        ]);
    }

    public function save(Request $request, string $workspace, ?int $invoice = null): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer'], 'issue_date' => ['required', 'date'], 'currency' => ['required', Rule::enum(Currency::class)], 'gst' => ['required', 'boolean'], 'bill_to' => ['nullable', 'string', 'max:500'], 'lines' => ['required', 'array', 'between:1,50'],
            'lines.*.article_id' => ['nullable', 'integer'], 'lines.*.description' => ['required', 'string', 'max:300'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'], 'lines.*.unit_price' => ['required', 'numeric', 'between:-1000000,1000000', 'decimal:0,2'],
        ]);

        return $this->data($this->invoice($this->invoices->save($this->workspace(), $request->user(), $data, $invoice ? $this->find($request, $invoice) : null)));
    }

    public function act(Request $request, string $workspace, int $invoice, string $action): JsonResponse
    {
        $found = $this->find($request, $invoice);
        $user = $request->user();
        match ($action) {
            'issue' => $this->invoices->issue($found, $user),
            'void' => $this->invoices->void($found, $user),
            'remind' => $this->invoices->remind($found, $user),
            'xero' => $this->xero->sendInvoice($found, $user),
            'paid' => $this->invoices->markPaid($found, $user, $request->validate(['paid_at' => ['required', 'date', 'before_or_equal:tomorrow']])['paid_at']),
        };

        return $this->data($this->invoice($this->find($request, $invoice)));
    }

    public function draftNextMonth(Request $request): JsonResponse
    {
        return $this->data(['created' => $this->invoices->draftNextMonth($this->workspace(), $request->user())]);
    }

    public function pdf(Request $request, string $workspace, int $invoice): Response
    {
        $found = $this->find($request, $invoice);

        return $this->invoices->pdf($found)->download("invoice $found->number");
    }

    public function checks(Request $request, InvoiceChecks $checks): JsonResponse
    {
        return $this->data($checks->run($this->workspace(), $request->user()));
    }

    public function details(Request $request): JsonResponse
    {
        return $this->data($this->invoiceDetails->show($this->workspace(), $request->user()));
    }

    public function saveDetails(Request $request): JsonResponse
    {
        return $this->data($this->invoiceDetails->save($this->workspace(), $request->user(), $request->validate([
            'business_name' => ['nullable', 'string', 'max:200'], 'business_number' => ['nullable', 'string', 'max:60'], 'address' => ['nullable', 'string', 'max:300'], 'bank_details' => ['nullable', 'string', 'max:600'], 'payment_note' => ['nullable', 'string', 'max:600'],
        ])));
    }

    /** A page to print from the browser. */
    public function document(Request $request, string $workspace, int $invoice): Response
    {
        return response()->view('public.invoice', ['invoice' => $found = $this->find($request, $invoice), 'from' => $this->invoiceDetails->of($found), 'workspace' => $this->workspace()])->withHeaders(['Cache-Control' => 'no-store, private', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'"]);
    }

    public function word(Request $request, string $workspace, int $invoice): Response
    {
        $found = $this->find($request, $invoice);

        return $this->invoices->word($found)->download("invoice $found->number");
    }

    public function revenue(Request $request): JsonResponse
    {
        return $this->data($this->invoices->revenue($this->workspace(), $request->user(), $request->integer('year') ?: (int) $this->invoices->today($this->workspace())->year));
    }

    /** The weekly rates invoices are converted with. They are entered by a Super Admin. */
    public function rates(Request $request, FxService $rates): JsonResponse
    {
        abort_unless($request->user()->hasPermission('money.invoices.view', $this->workspace()), 403);

        return $this->data(array_slice($rates->recent(), 0, 12));
    }

    public function costs(Request $request, CostService $costs): JsonResponse
    {
        $year = $request->integer('year') ?: (int) $this->invoices->today($this->workspace())->year;

        return response()->json(['data' => $costs->year($this->workspace(), $request->user(), $year), 'categories' => array_map(fn ($value, $label) => compact('value', 'label'), array_keys(CostEntry::CATEGORIES), CostEntry::CATEGORIES), 'can_change' => $request->user()->hasPermission('money.invoices.update', $this->workspace())]);
    }

    public function saveCost(Request $request, CostService $costs, string $workspace, ?int $cost = null): JsonResponse
    {
        $costs->save($this->workspace(), $request->user(), $request->validate(['month' => ['required', 'date_format:Y-m'], 'category' => ['required', Rule::in(array_keys(CostEntry::CATEGORIES))], 'description' => ['required', 'string', 'max:200'], 'amount_aud' => ['required', 'numeric', 'min:0.01', 'max:9999999', 'decimal:0,2'], 'client_id' => ['sometimes', 'nullable', 'integer'], 'article_id' => ['sometimes', 'nullable', 'integer']]), $cost);

        return $this->data(null);
    }

    public function deleteCost(Request $request, CostService $costs, string $workspace, int $cost): JsonResponse
    {
        $costs->delete($this->workspace(), $request->user(), $cost);

        return $this->data(null);
    }

    public function writerInvoices(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->pay->overview($this->workspace(), $request->user(), $this->month($request)), 'pay_run' => $this->pay->payRun($this->month($request)), 'xero' => $this->connections->for(PlatformIntegrationProvider::Xero, $this->workspace()->id) !== null]);
    }

    public function approveMatched(Request $request): JsonResponse
    {
        return $this->data(['approved' => $this->pay->approveMatched($this->workspace(), $request->user(), $this->month($request))]);
    }

    public function reviewWriterInvoice(Request $request, string $workspace, int $invoice, string $action): JsonResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:2000']])['note'] ?? null;
        $action === 'xero' ? $this->xero->sendWriterBill($this->workspace(), $request->user(), $invoice) : $this->pay->review($this->workspace(), $request->user(), $invoice, $action, $note);

        return $this->data(null);
    }

    public function downloadWriterInvoice(Request $request, string $workspace, int $invoice): Response
    {
        return $this->pay->download($this->workspace(), $request->user(), $invoice);
    }

    public function ownPay(Request $request): JsonResponse
    {
        return $this->data($this->pay->own($this->workspace(), $request->user(), $this->month($request)));
    }

    public function uploadOwnInvoice(Request $request): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0', 'max:9999999', 'decimal:0,2'], 'file' => ['required', 'file', 'max:10240', 'mimes:pdf,doc,docx,png,jpg,jpeg']]);
        $this->pay->upload($this->workspace(), $request->user(), $this->month($request), (float) $data['amount'], $request->file('file'));

        return $this->ownPay($request);
    }

    private function month(Request $request): CarbonImmutable
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null;

        return $month ? CarbonImmutable::parse("$month-01") : $this->invoices->today($this->workspace())->startOfMonth();
    }

    /** The currency agreed with each client, and the address on their last invoice, to start a new one with. */
    private function clients(Workspace $space, User $user): Collection
    {
        $addresses = Invoice::query()->whereBelongsTo($space)->whereNotNull('bill_to')->orderBy('id')->pluck('bill_to', 'client_id');

        return Client::query()->visibleTo($user, $space)->whereBelongsTo($space)->with('commercial:id,client_id,currency')->orderBy('name')->get(['id', 'name'])
            ->map(fn (Client $client) => ['value' => $client->id, 'label' => $client->name, 'currency' => $client->commercial?->currency->value, 'bill_to' => $addresses[$client->id] ?? null]);
    }

    private function find(Request $request, int $id): Invoice
    {
        return $this->invoices->find($this->workspace(), $request->user(), $id);
    }

    private function invoice(Invoice $invoice): array
    {
        // A draft has no fixed rate yet, so its AUD figure is an estimate at the rate of its week.
        $rate = $invoice->rate_to_aud ?? $this->rates[$invoice->currency->value.$invoice->issue_date->format('oW')] ??= $this->fx->forDate($invoice->currency, $invoice->issue_date)['rate'] ?? null;
        $overdue = $invoice->status->value === 'issued' && $invoice->due_date->toDateString() < $this->invoices->today($this->workspace())->toDateString();

        return [
            'id' => $invoice->id, 'number' => $invoice->number, 'client' => $invoice->client->only(['id', 'name']), 'issue_date' => $invoice->issue_date->toDateString(), 'due_date' => $invoice->due_date->toDateString(), 'currency' => $invoice->currency->value, 'gst' => $invoice->gst,
            'subtotal' => $invoice->subtotal, 'gst_amount' => $invoice->gst_amount, 'total' => $invoice->total, 'total_aud' => $rate === null ? null : round((float) $invoice->total * (float) $rate, 2), 'rate_to_aud' => $rate, 'rate_fixed' => $invoice->rate_to_aud !== null, 'bill_to' => $invoice->bill_to, 'paid_at' => $invoice->paid_at?->toDateString(),
            'xero' => $invoice->xero_id ? ($invoice->xero_status ?: 'DRAFT') : null,
            'status' => $overdue ? 'overdue' : $invoice->status->value, 'lines' => $invoice->lines->map->only(['description', 'quantity', 'unit_price', 'amount', 'article_id']),
        ];
    }
}
