<?php

namespace App\Services\Money;

use App\Enums\ActivityEvent;
use App\Enums\ArticleStage;
use App\Enums\BillingModel;
use App\Enums\ClientStatus;
use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OutboxStatus;
use App\Models\Article;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\DateTime\DateTimePreferenceService;
use App\Services\Messaging\OutboxService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Platform\PortalDefaults;
use App\Support\Pagination;
use App\Support\PdfDocument;
use App\Support\WordDocument;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Client invoices. Amounts and the exchange rate are fixed when an invoice is
 * issued. Issuing needs payment approval. Next month's drafts can prepare
 * themselves, but a person issues them. Nothing is sent to Xero or a client
 * from here; reminders become outbox drafts.
 */
class InvoiceService
{
    public function __construct(private FxService $fx, private ActivityLogger $activity, private OutboxService $outbox, private PortalNotifier $notifier, private DateTimePreferenceService $dates, private InvoiceDetails $details) {}

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $this->allow($user, $workspace, 'money.invoices.view');
        $today = $this->today($workspace);
        $status = $filters['status'] ?? null;

        return Pagination::paginate(Invoice::query()->whereBelongsTo($workspace)->with(['client:id,name,slug', 'lines'])
            ->when($status === 'overdue', fn (Builder $q) => $q->where('status', InvoiceStatus::Issued)->whereDate('due_date', '<', $today))
            ->when($status === 'issued', fn (Builder $q) => $q->where('status', InvoiceStatus::Issued)->whereDate('due_date', '>=', $today))
            ->when(in_array($status, ['draft', 'paid', 'void'], true), fn (Builder $q) => $q->where('status', $status))
            ->when($filters['client_id'] ?? null, fn ($q, $id) => $q->where('client_id', (int) $id))
            ->latest('issue_date')->latest('id'), $filters);
    }

    /** Totals in AUD at each invoice's own fixed rate. */
    public function totals(Workspace $workspace, User $user): array
    {
        $this->allow($user, $workspace, 'money.invoices.view');
        $today = $this->today($workspace);
        $sum = fn (Builder $query) => ['aud' => round((float) $query->sum(DB::raw('total * rate_to_aud')), 2), 'count' => $query->count()];
        $issued = fn () => Invoice::query()->whereBelongsTo($workspace)->where('status', InvoiceStatus::Issued);

        return [
            'paid' => $sum(Invoice::query()->whereBelongsTo($workspace)->where('status', InvoiceStatus::Paid)->whereBetween('paid_at', [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()])),
            'outstanding' => $sum($issued()->whereDate('due_date', '>=', $today->toDateString())),
            'overdue' => $sum($issued()->whereDate('due_date', '<', $today->toDateString())),
            'drafts' => Invoice::query()->whereBelongsTo($workspace)->where('status', InvoiceStatus::Draft)->count(),
        ];
    }

    public function find(Workspace $workspace, User $user, int $id): Invoice
    {
        $this->allow($user, $workspace, 'money.invoices.view');

        return Invoice::query()->whereBelongsTo($workspace)->with(['client', 'lines'])->findOrFail($id);
    }

    /** @param array{client_id: int, issue_date: string, currency: string, gst: bool, lines: list<array>} $data */
    public function save(Workspace $workspace, User $user, array $data, ?Invoice $invoice = null): Invoice
    {
        $this->allow($user, $workspace, $invoice ? 'money.invoices.update' : 'money.invoices.create');

        return $this->write($workspace, $user, $data, $invoice);
    }

    /** Without a person it comes from the monthly drafts. */
    private function write(Workspace $workspace, ?User $user, array $data, ?Invoice $invoice = null): Invoice
    {
        $client = Client::query()->whereBelongsTo($workspace)->with('commercial')->findOrFail($data['client_id']);
        $agreed = $client->commercial?->currency->value;
        if ($agreed && $agreed !== $data['currency']) {
            throw ValidationException::withMessages(['currency' => "$client->name is invoiced in $agreed. Change the terms of the client first."]);
        }

        return DB::transaction(function () use ($workspace, $user, $data, $invoice, $client) {
            DB::select('select pg_advisory_xact_lock(48175, ?)', [$workspace->id]);
            $invoice = $invoice ? Invoice::query()->lockForUpdate()->findOrFail($invoice->id) : new Invoice(['workspace_id' => $workspace->id, 'number' => $this->nextNumber($workspace), 'created_by' => $user?->id, 'status' => InvoiceStatus::Draft]);
            if ($invoice->status !== InvoiceStatus::Draft) {
                throw ValidationException::withMessages(['status' => 'An issued invoice cannot be changed. Void it and create a new one.']);
            }
            // Whole cents throughout, so lines always add up to the total.
            $lines = array_map(fn ($line) => ['workspace_id' => $workspace->id, 'description' => $line['description'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'amount' => round($line['quantity'] * $line['unit_price'], 2), 'article_id' => $line['article_id'] ?? null], $data['lines']);
            $pieces = array_filter(array_column($lines, 'article_id'));
            if (Article::query()->whereBelongsTo($client)->whereKey($pieces)->count() !== count($pieces)) {
                throw ValidationException::withMessages(['lines' => 'A line refers to a piece of another client, or to the same piece twice.']);
            }
            $cents = array_sum(array_map(fn ($line) => (int) round($line['amount'] * 100), $lines));
            $gst = ! empty($data['gst']) ? (int) round($cents / 10) : 0;
            $issue = CarbonImmutable::parse($data['issue_date']);
            $invoice->fill([
                'client_id' => $client->id, 'issue_date' => $issue->toDateString(), 'due_date' => $issue->addDays(PortalDefaults::get('invoice_terms_days'))->toDateString(), 'currency' => $data['currency'], 'gst' => ! empty($data['gst']),
                'bill_to' => array_key_exists('bill_to', $data) ? ($data['bill_to'] ?: null) : ($invoice->bill_to ?? $this->billTo($client)),
                'subtotal' => $cents / 100, 'gst_amount' => $gst / 100, 'total' => ($cents + $gst) / 100,
            ])->save();
            $invoice->lines()->delete();
            $invoice->lines()->createMany($lines);
            if ($invoice->wasRecentlyCreated) {
                $this->activity->log(ActivityEvent::InvoiceCreated, $workspace, $user, $invoice, ['number' => $invoice->number]);
            }

            return $invoice->load(['client', 'lines']);
        });
    }

    /**
     * Drafts next month's invoice for each active client that has none yet: the
     * fee of a retainer, or for per-piece clients the pieces they approved since
     * the start of last month that no invoice charges for yet.
     */
    public function draftNextMonth(Workspace $workspace, User $user): int
    {
        $this->allow($user, $workspace, 'money.invoices.create');

        return $this->draftMonth($workspace, $user);
    }

    /** The same drafts, prepared by themselves from the day set by a Super Admin. A person still checks and issues each one. */
    public function draftScheduled(Workspace $workspace): int
    {
        $day = PortalDefaults::get('invoice_draft_day');
        $today = $this->today($workspace);
        if ($day === 0 || $today->day < $day) {
            return 0;
        }
        $drafted = $this->draftMonth($workspace, null);
        if ($drafted) {
            $month = $today->startOfMonth()->addMonth();
            $this->notifier->send($workspace->id, $this->notifier->managers($workspace->id), 'invoice.drafts', "$drafted ".($drafted === 1 ? 'invoice' : 'invoices')." drafted for {$month->format('F Y')}. Check each one before it is issued.", 'accounting', $month->format('Y-m').":$drafted");
        }

        return $drafted;
    }

    private function draftMonth(Workspace $workspace, ?User $user): int
    {
        $issue = $this->today($workspace)->startOfMonth()->addMonth();

        return DB::transaction(function () use ($workspace, $user, $issue) {
            DB::select('select pg_advisory_xact_lock(48175, ?)', [$workspace->id]);
            $clients = Client::query()->whereBelongsTo($workspace)->where('status', ClientStatus::Active)->with('commercial')
                ->whereHas('commercial', fn ($q) => $q->where(fn ($q) => $q->where('billing_model', BillingModel::Retainer)->where('retainer_fee', '>', 0))
                    ->orWhere(fn ($q) => $q->where('billing_model', BillingModel::PayPerPiece)->where(fn ($q) => $q->where('piece_price', '>', 0)->orWhere('word_price', '>', 0)->orWhereNotNull('type_prices'))))
                // A draft somebody voided is not made again by itself.
                ->whereDoesntHave('invoices', fn ($q) => $q->when($user, fn ($q) => $q->where('status', '!=', InvoiceStatus::Void))->whereBetween('issue_date', [$issue->toDateString(), $issue->endOfMonth()->toDateString()]))->orderBy('name')->get();
            $drafted = 0;
            foreach ($clients as $client) {
                $lines = $client->commercial->billing_model === BillingModel::PayPerPiece ? $this->pieceLines($client, $issue)
                    : [['description' => "Content retainer, {$issue->format('F Y')}", 'quantity' => 1, 'unit_price' => (float) $client->commercial->retainer_fee]];
                if ($lines === []) {
                    continue;
                }
                $this->write($workspace, $user, [
                    'client_id' => $client->id, 'issue_date' => $issue->toDateString(), 'currency' => $client->commercial->currency->value, 'gst' => $client->commercial->currency === Currency::Aud,
                    'lines' => $lines,
                ]);
                $drafted++;
            }

            return $drafted;
        });
    }

    /** One line per approved piece at the price of its content type or the general one: per piece, or else its words at the word price. */
    private function pieceLines(Client $client, CarbonImmutable $issue): array
    {
        $terms = $client->commercial;
        $since = CarbonImmutable::parse($issue->subMonths(2)->toDateString(), $this->dates->workspaceBusinessPreferences($client->workspace)['timezone'])->utc();

        return $client->articles()->whereIn('stage', ArticleStage::done())->where('client_approved_at', '>=', $since)
            ->whereNotIn('id', InvoiceLine::query()->whereNotNull('article_id')->whereHas('invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Void))->select('article_id'))
            ->orderBy('client_approved_at')->limit(50)->get()->map(function (Article $article) use ($terms) {
                $price = $terms->priceFor($article->content_type?->value);

                return [
                    'description' => mb_substr($article->title, 0, 270).($price['piece'] > 0 ? '' : ' ('.number_format($article->word_count).' words)'), 'quantity' => 1, 'article_id' => $article->id,
                    'unit_price' => $price['piece'] > 0 ? $price['piece'] : round($article->word_count * (float) $price['word'], 2),
                ];
            })->filter(fn (array $line) => $line['unit_price'] > 0)->values()->all();
    }

    public function issue(Invoice $invoice, User $user): Invoice
    {
        $this->allow($user, $invoice->workspace, 'money.payments.approve');

        return DB::transaction(function () use ($invoice, $user) {
            $invoice = $this->lock($invoice, InvoiceStatus::Draft, 'Only a draft can be issued.');
            $rate = $this->fx->forDate($invoice->currency, $invoice->issue_date)
                ?? throw ValidationException::withMessages(['currency' => "There is no {$invoice->currency->value} exchange rate for the week of this invoice. Add it first."]);
            $invoice->update(['status' => InvoiceStatus::Issued, 'rate_to_aud' => $rate['rate'], 'rate_week' => $rate['week'], 'issuer' => $this->details->for($invoice->workspace), 'approved_by' => $user->id]);
            $this->activity->log(ActivityEvent::InvoiceIssued, $invoice->workspace, $user, $invoice, ['number' => $invoice->number]);

            return $invoice;
        });
    }

    public function markPaid(Invoice $invoice, User $user, string $date): Invoice
    {
        $this->allow($user, $invoice->workspace, 'money.invoices.update');

        return DB::transaction(function () use ($invoice, $user, $date) {
            $invoice = $this->lock($invoice, InvoiceStatus::Issued, 'Only an issued invoice can be marked as paid.');
            $invoice->update(['status' => InvoiceStatus::Paid, 'paid_at' => $date]);
            $this->outbox->cancelReminders($invoice, $user);
            $this->activity->log(ActivityEvent::InvoicePaid, $invoice->workspace, $user, $invoice, ['number' => $invoice->number]);

            return $invoice;
        });
    }

    public function void(Invoice $invoice, User $user): Invoice
    {
        $this->allow($user, $invoice->workspace, 'money.payments.approve');

        return DB::transaction(function () use ($invoice, $user) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if (in_array($invoice->status, [InvoiceStatus::Paid, InvoiceStatus::Void], true)) {
                throw ValidationException::withMessages(['status' => 'This invoice can no longer be voided.']);
            }
            $invoice->update(['status' => InvoiceStatus::Void]);
            $this->outbox->cancelReminders($invoice, $user);
            $this->activity->log(ActivityEvent::InvoiceVoided, $invoice->workspace, $user, $invoice, ['number' => $invoice->number]);

            return $invoice;
        });
    }

    /** Drafts one reminder per invoice and step (7, 14 and 21 days overdue). A missed day is caught up with the latest step only. */
    public function draftReminders(Workspace $workspace): int
    {
        $drafted = 0;
        $this->tidyReminders($workspace);
        Invoice::query()->whereBelongsTo($workspace)->where('status', InvoiceStatus::Issued)->whereDate('due_date', '<=', $this->today($workspace)->subDays(min(config('portal.invoice_reminder_days')))->toDateString())->with('client.workspace')->each(function (Invoice $invoice) use (&$drafted) {
            $drafted += $this->draftReminder($invoice, null, $this->step($invoice)) ? 1 : 0;
        });

        return $drafted;
    }

    /** By hand. It takes the place of the automatic one that is due, so the client never gets both. */
    public function remind(Invoice $invoice, User $user): bool
    {
        $this->allow($user, $invoice->workspace, 'money.invoices.remind');
        if ($invoice->status !== InvoiceStatus::Issued) {
            throw ValidationException::withMessages(['status' => 'Reminders are for issued, unpaid invoices.']);
        }
        if ($this->reminders($invoice)->whereIn('status', [OutboxStatus::Waiting, OutboxStatus::Approved, OutboxStatus::Held])->exists()) {
            throw ValidationException::withMessages(['email' => 'A reminder for this invoice already waits in the outbox.']);
        }
        $step = $this->step($invoice);
        $step = $step && $this->reminders($invoice)->where('reminder_step', $step)->doesntExist() ? $step : null;

        return $this->draftReminder($invoice, $user, $step)
            ?: throw ValidationException::withMessages(['email' => 'The client has no contact email, or a reminder was already drafted today.']);
    }

    /** The step an invoice has reached, or null before the first. */
    private function step(Invoice $invoice): ?int
    {
        $days = (int) $invoice->due_date->toImmutable()->startOfDay()->diffInDays($this->today($invoice->workspace)->toDateString());

        return max([0, ...array_filter(config('portal.invoice_reminder_days'), fn ($day) => $day <= $days)]) ?: null;
    }

    private function reminders(Invoice $invoice): Builder
    {
        return OutboxMessage::query()->where('workspace_id', $invoice->workspace_id)->where('source', OutboxMessage::REMINDER)->where('invoice_id', $invoice->id);
    }

    private function draftReminder(Invoice $invoice, ?User $user, ?int $step): bool
    {
        $contact = $invoice->client->contacts()->whereNotNull('email')->orderBy('id')->first();
        if ($step && ! $user) {
            $this->notifier->send($invoice->workspace_id, $this->notifier->managers($invoice->workspace_id), 'invoice.overdue', "Invoice {$invoice->number} for {$invoice->client->name} is $step days overdue. ".($contact ? 'A reminder waits for a Super Admin.' : 'The client has no contact email.'), 'accounting', "$invoice->id:$step");
        }
        if (! $contact) {
            return false;
        }

        return DB::transaction(function () use ($invoice, $user, $step, $contact) {
            // Paid while the list was being read.
            if (Invoice::query()->lockForUpdate()->find($invoice->id)?->status !== InvoiceStatus::Issued) {
                return false;
            }
            $message = $this->outbox->draft($invoice->client, $user, [
                'to' => $contact->email, 'source' => OutboxMessage::REMINDER, 'source_key' => "invoice:$invoice->id:".($step ?? 'manual:'.$this->today($invoice->workspace)->toDateString()), 'invoice_id' => $invoice->id, 'reminder_step' => $step,
                ...$this->reminderText($invoice, $contact->name),
            ]);
            if ($message->wasRecentlyCreated) {
                $this->outbox->cancelReminders($invoice, $user, newer: $message);
            }

            return $message->wasRecentlyCreated;
        });
    }

    /** Without the amount: the Team Leader reads it, and they may not see prices. The client has it on the invoice. */
    private function reminderText(Invoice $invoice, ?string $name): array
    {
        return [
            'subject' => "Reminder: invoice {$invoice->number}",
            'body' => "Hi $name,\n\nInvoice {$invoice->number} was due on {$invoice->due_date->format('j F Y')} and is still open. If you have already paid it, please ignore this message.\n\nThank you",
        ];
    }

    /** Cancels what waits for an invoice that is settled, and takes amounts out of reminders from before that rule. */
    private function tidyReminders(Workspace $workspace): void
    {
        OutboxMessage::query()->whereBelongsTo($workspace)->where('source', OutboxMessage::REMINDER)->whereIn('status', [OutboxStatus::Waiting, OutboxStatus::Approved, OutboxStatus::Held])->whereNotNull('invoice_id')->pluck('invoice_id')->unique()
            ->each(fn (int $id) => DB::transaction(function () use ($id) {
                $invoice = Invoice::query()->with('client')->lockForUpdate()->findOrFail($id);
                if ($invoice->status !== InvoiceStatus::Issued) {
                    $this->outbox->cancelReminders($invoice);

                    return;
                }
                $name = $invoice->client->contacts()->whereNotNull('email')->orderBy('id')->value('name');
                $this->reminders($invoice)->with(['client', 'workspace'])->whereIn('status', [OutboxStatus::Waiting, OutboxStatus::Approved, OutboxStatus::Held])->lockForUpdate()->get()
                    ->filter(fn (OutboxMessage $message) => ReminderRules::mentionsAmount("$message->subject\n$message->body", $invoice))
                    ->each(fn (OutboxMessage $message) => $this->outbox->rewriteReminder($message, ...array_values($this->reminderText($invoice, $name))));
            }));
    }

    /** Issued and paid invoices per month, in AUD without GST. */
    public function revenue(Workspace $workspace, User $user, int $year): array
    {
        $this->allow($user, $workspace, 'money.revenue.view');
        $query = fn () => Invoice::query()->where('invoices.workspace_id', $workspace->id)->whereIn('invoices.status', [InvoiceStatus::Issued, InvoiceStatus::Paid])->whereYear('invoices.issue_date', $year);
        $months = $query()->toBase()->selectRaw('extract(month from issue_date)::int as month, sum(subtotal * rate_to_aud) as total')->groupBy('month')->pluck('total', 'month');
        $xero = XeroLedger::byMonth($workspace, 'income', $year);
        $names = XeroLedger::byContact($workspace, 'income', $year);
        $top = $query()->toBase()->join('clients', 'clients.id', '=', 'invoices.client_id')->selectRaw('clients.name, sum(invoices.subtotal * invoices.rate_to_aud) as total')->groupBy('clients.id', 'clients.name')->pluck('total', 'name');
        $names->each(fn ($total, $name) => $top[$name] = (float) ($top[$name] ?? 0) + $total);

        // The same months of the year before, so an unfinished year is compared fairly.
        $until = min($this->today($workspace)->toDateString(), "$year-12-31");
        $period = [($year - 1).'-01-01', CarbonImmutable::parse($until)->subYearNoOverflow()->toDateString()];
        $before = XeroLedger::between($workspace, 'income', ...$period) + (float) Invoice::query()->whereBelongsTo($workspace)->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid])->whereBetween('issue_date', $period)->sum(DB::raw('subtotal * rate_to_aud'));
        $total = round((float) $months->sum() + array_sum($xero), 2);
        $writers = Article::query()->whereBelongsTo($workspace)->whereYear('client_approved_at', $year)->whereNotNull('assigned_writer_id')->distinct()->count('assigned_writer_id');

        return [
            'previous' => round($before, 2), 'growth' => $before > 0 ? round(($total - $before) * 100 / $before, 1) : null, 'writers' => $writers, 'per_writer' => $writers ? round($total / $writers, 2) : null,
            'year' => $year, 'months' => array_map(fn ($month) => ['month' => $month, 'total' => round((float) ($months[$month] ?? 0) + ($xero[$month] ?? 0), 2)], range(1, 12)),
            'total' => $total, 'from_xero' => round(array_sum($xero), 2),
            'top_clients' => $top->sortDesc()->take(5)->map(fn ($total, $name) => ['name' => $name, 'total' => round((float) $total, 2)])->values(),
        ];
    }

    public function word(Invoice $invoice): WordDocument
    {
        return $this->layout($invoice, new WordDocument);
    }

    public function pdf(Invoice $invoice): PdfDocument
    {
        return $this->layout($invoice, new PdfDocument("Invoice $invoice->number"));
    }

    /** The address printed on the client's last invoice. */
    private function billTo(Client $client): ?string
    {
        return Invoice::query()->whereBelongsTo($client)->whereNotNull('bill_to')->latest('id')->value('bill_to');
    }

    /**
     * @template T of WordDocument|PdfDocument
     *
     * @param  T  $document
     * @return T
     */
    private function layout(Invoice $invoice, WordDocument|PdfDocument $document): WordDocument|PdfDocument
    {
        $from = $this->details->of($invoice);
        $money = fn ($value) => $invoice->currency->value.' '.number_format((float) $value, 2);
        $title = (['draft' => 'Draft invoice', 'void' => 'Void invoice'][$invoice->status->value] ?? ($invoice->gst ? 'Tax invoice' : 'Invoice'))." $invoice->number";

        $document->heading($title)
            ->text('**From** '.implode(', ', array_filter([$from['business_name'], $from['address'], $from['business_number']])))->text('**To** '.implode(', ', array_filter([$invoice->client->name, preg_replace('/\s*\R\s*/u', ', ', (string) $invoice->bill_to)])))
            ->text("**Issued** {$invoice->issue_date->format('j F Y')}")->text("**Due** {$invoice->due_date->format('j F Y')}")
            ->table([['Description', 'Quantity', 'Price', 'Amount'], ...$invoice->lines->map(fn ($line) => [$line->description, (string) (float) $line->quantity, number_format((float) $line->unit_price, 2), number_format((float) $line->amount, 2)])->all()])
            ->text("Subtotal: {$money($invoice->subtotal)}")->text($invoice->gst ? "GST: {$money($invoice->gst_amount)}" : '')->text("**Total: {$money($invoice->total)}**")
            ->text($invoice->paid_at ? "Paid on {$invoice->paid_at->format('j F Y')}" : '');
        if (! $invoice->paid_at && $from['bank_details']) {
            $document->heading('How to pay', 3)->text($from['bank_details']);
        }

        return $document->text("Reference: invoice $invoice->number")->text((string) $from['payment_note']);
    }

    public function today(Workspace $workspace): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->dates->workspaceBusinessPreferences($workspace)['timezone'])->toDateString());
    }

    private function nextNumber(Workspace $workspace): string
    {
        $last = Invoice::query()->whereBelongsTo($workspace)->whereRaw("number ~ '^[0-9]{1,15}$'")->selectRaw('max(number::bigint) as last')->value('last');

        return (string) (($last ?? 0) + 1);
    }

    private function lock(Invoice $invoice, InvoiceStatus $expected, string $message): Invoice
    {
        $invoice = Invoice::query()->with(['workspace', 'client'])->lockForUpdate()->findOrFail($invoice->id);
        if ($invoice->status !== $expected) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $invoice;
    }

    private function allow(User $user, Workspace $workspace, string $permission): void
    {
        abort_unless($user->hasPermission($permission, $workspace), 403);
    }
}
