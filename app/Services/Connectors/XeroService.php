<?php

namespace App\Services\Connectors;

use App\Enums\ActivityEvent;
use App\Enums\IntegrationProvider;
use App\Enums\InvoiceStatus;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Enums\WriterInvoiceStatus;
use App\Models\Invoice;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterInvoice;
use App\Services\Audit\ActivityLogger;
use App\Services\Messaging\OutboxService;
use App\Services\Notifications\PortalNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Puts issued invoices and approved writer invoices in Xero as drafts, one at a
 * time and only when a person asks. A person approves and sends them in Xero.
 * Payments are only read back. No money is moved from here.
 */
class XeroService
{
    private const API = 'https://api.xero.com/api.xro/2.0/';

    public function __construct(private ServiceConnections $connections, private ActivityLogger $activity, private PortalNotifier $notifier, private OutboxService $outbox) {}

    public function sendInvoice(Invoice $invoice, User $user): Invoice
    {
        abort_unless($user->hasPermission('money.payments.approve', $invoice->workspace_id), 403);

        return Cache::lock("xero:invoice:$invoice->id", 90)->block(60, function () use ($invoice, $user) {
            $invoice = $invoice->refresh()->load(['lines', 'client', 'workspace']);
            if ($invoice->xero_id) {
                throw ValidationException::withMessages(['status' => 'This invoice is already in Xero.']);
            }
            if ($invoice->status !== InvoiceStatus::Issued) {
                throw ValidationException::withMessages(['status' => 'Only an issued, unpaid invoice can go to Xero.']);
            }
            $contact = trim((string) ($invoice->client->integrations()->where('provider', IntegrationProvider::Xero)->first()?->credentials['reference'] ?? ''));
            $account = $this->connections->require(Provider::Xero, $invoice->workspace_id)->setting('sales_account');
            $saved = $this->create($invoice->workspace_id, (string) $invoice->number, "Portal invoice $invoice->id", [
                'Type' => 'ACCREC', 'Contact' => Str::isUuid($contact) ? ['ContactID' => $contact] : ['Name' => $contact ?: $invoice->client->name],
                'Date' => $invoice->issue_date->toDateString(), 'DueDate' => $invoice->due_date->toDateString(), 'CurrencyCode' => $invoice->currency->value, 'LineAmountTypes' => $invoice->gst ? 'Exclusive' : 'NoTax',
                'LineItems' => $invoice->lines->map(fn ($line) => array_filter(['Description' => $line->description, 'Quantity' => (float) $line->quantity, 'UnitAmount' => (float) $line->unit_price, 'LineAmount' => (float) $line->amount, 'AccountCode' => $account], fn ($value) => $value !== null && $value !== ''))->all(),
            ]);
            $invoice->update(['xero_id' => $saved['InvoiceID'], 'xero_status' => $saved['Status'] ?? 'DRAFT']);
            $this->activity->log(ActivityEvent::XeroDraftCreated, $invoice->workspace, $user, $invoice, ['number' => $invoice->number]);
            if (isset($saved['Total']) && abs((float) $saved['Total'] - (float) $invoice->total) > 0.01) {
                // Saved, but the tax settings of the account give another total. Whoever approves it in Xero has to know.
                $this->notifier->send($invoice->workspace_id, $this->notifier->managers($invoice->workspace_id), 'invoice.xero', "Invoice $invoice->number has another total in Xero. Check its tax before you approve it there.", 'accounting', "$invoice->id:total");
            }

            return $invoice;
        });
    }

    public function sendWriterBill(Workspace $workspace, User $user, int $id): WriterInvoice
    {
        abort_unless($user->hasPermission('money.payments.approve', $workspace), 403);

        return Cache::lock("xero:bill:$id", 90)->block(60, function () use ($workspace, $user, $id) {
            $bill = WriterInvoice::query()->whereBelongsTo($workspace)->with('user')->findOrFail($id);
            if ($bill->xero_id || $bill->status !== WriterInvoiceStatus::Approved) {
                throw ValidationException::withMessages(['status' => $bill->xero_id ? 'This invoice is already in Xero.' : 'Approve this invoice first.']);
            }
            $today = CarbonImmutable::today();
            $saved = $this->create($workspace->id, "PORTAL-WRITER-$bill->id", "Portal writer invoice $bill->id", [
                'Type' => 'ACCPAY', 'Contact' => ['Name' => $bill->user->name], 'Date' => $today->toDateString(), 'DueDate' => $today->addDays(7)->toDateString(), 'CurrencyCode' => 'AUD', 'LineAmountTypes' => 'NoTax',
                'LineItems' => [array_filter(['Description' => 'Writing, '.$bill->month->format('F Y'), 'Quantity' => 1, 'UnitAmount' => (float) $bill->uploaded_amount, 'AccountCode' => $this->connections->require(Provider::Xero, $workspace->id)->setting('cost_account')])],
            ]);
            $bill->update(['xero_id' => $saved['InvoiceID'], 'xero_status' => $saved['Status'] ?? 'DRAFT']);
            $this->activity->log(ActivityEvent::XeroDraftCreated, $workspace, $user, $bill, ['writer' => $bill->user->name]);

            return $bill;
        });
    }

    /** What became of the drafts in Xero. A payment recorded there marks the invoice paid here. */
    public function readPayments(Workspace $workspace): int
    {
        $paid = 0;
        $open = fn (string $model) => $model::query()->whereBelongsTo($workspace)->whereNotNull('xero_id')->where(fn ($q) => $q->whereNull('xero_status')->orWhereNotIn('xero_status', ['PAID', 'VOIDED', 'DELETED']))->get();
        $rows = $open(Invoice::class)->concat($open(WriterInvoice::class));
        foreach ($rows->chunk(40) as $chunk) {
            $found = collect($this->call($workspace->id, 'GET', ['query' => ['IDs' => $chunk->pluck('xero_id')->implode(',')]])['Invoices'] ?? [])->keyBy('InvoiceID');
            foreach ($chunk as $row) {
                $status = $found[$row->xero_id]['Status'] ?? null;
                if (! $status || $status === $row->xero_status) {
                    continue;
                }
                $row->update(['xero_status' => mb_substr($status, 0, 30)]);
                if (! $row instanceof Invoice) {
                    continue;
                }
                if ($status === 'PAID' && Invoice::query()->whereKey($row->id)->where('status', InvoiceStatus::Issued)->update(['status' => InvoiceStatus::Paid, 'paid_at' => $this->date($found[$row->xero_id]['FullyPaidOnDate'] ?? null)])) {
                    $this->activity->log(ActivityEvent::InvoicePaid, $workspace, null, $row, ['number' => $row->number], 'xero');
                    // Reminders that did not leave yet are stopped at once. Sending checks the invoice again anyway.
                    DB::transaction(fn () => $this->outbox->cancelReminders(Invoice::query()->lockForUpdate()->findOrFail($row->id)));
                    $paid++;
                } elseif (in_array($status, ['VOIDED', 'DELETED'], true)) {
                    $this->notifier->send($workspace->id, $this->notifier->managers($workspace->id), 'invoice.xero', "Invoice $row->number was removed in Xero. It still counts in the portal until you void it.", 'accounting', "$row->id:$status");
                }
            }
        }

        return $paid;
    }

    /**
     * Approved and paid invoices, bills and credit notes since a day, without tax and in AUD at the rate Xero
     * used. A credit note counts below zero.
     *
     * @return list<array{xero_id: string, kind: string, number: ?string, contact: ?string, date: string, currency: string, subtotal: float, amount_aud: float}>
     */
    public function ledger(int $workspaceId, CarbonImmutable $from): array
    {
        return [...$this->records($workspaceId, $from, 'Invoice', ['ACCREC' => 'income', 'ACCPAY' => 'cost'], 1), ...$this->records($workspaceId, $from, 'CreditNote', ['ACCRECCREDIT' => 'income', 'ACCPAYCREDIT' => 'cost'], -1)];
    }

    /** @param array<string, string> $kinds type in Xero => kind here */
    private function records(int $workspaceId, CarbonImmutable $from, string $what, array $kinds, int $sign): array
    {
        $rows = [];
        for ($page = 1; ; $page++) {
            if ($page > 200) {
                // Half of the figures would look like all of them.
                throw new ConnectorException('Xero has more invoices than can be read at once.');
            }
            $found = $this->since($workspaceId, $from, $page, $what);
            foreach ($found as $row) {
                $kind = $kinds[$row['Type'] ?? ''] ?? null;
                $id = $row["{$what}ID"] ?? null;
                // Xero can only leave out drafts and voided ones for invoices, so credit notes are checked here.
                if (! $kind || blank($id) || ! isset($row['SubTotal'], $row['Date']) || ($what === 'CreditNote' && ! in_array($row['Status'] ?? null, ['AUTHORISED', 'PAID'], true))) {
                    continue;
                }
                $rows[$id] = ['xero_id' => $id, 'kind' => $kind, 'number' => mb_substr((string) ($row["{$what}Number"] ?? ''), 0, 100) ?: null, 'contact' => mb_substr((string) ($row['Contact']['Name'] ?? ''), 0, 300) ?: null, 'date' => $this->date($row['Date']),
                    'currency' => (string) ($row['CurrencyCode'] ?? 'AUD'), 'subtotal' => $sign * (float) $row['SubTotal'], 'amount_aud' => round($sign * (float) $row['SubTotal'] * $this->toAud($row), 2)];
            }
            if (count($found) < 100) {
                return array_values($rows);
            }
        }
    }

    /**
     * Xero has no list of exchange rates. It puts the rate of the day on every invoice in another currency, so
     * the newest one of the week gives the rate.
     *
     * @return array<string, float> currency => AUD for one unit
     */
    public function rates(int $workspaceId, CarbonImmutable $week): array
    {
        $rates = [];
        foreach ($this->since($workspaceId, $week, 1) as $row) {
            $currency = (string) ($row['CurrencyCode'] ?? 'AUD');
            if ($currency !== 'AUD' && (float) ($row['CurrencyRate'] ?? 0) > 0) {
                $rates[$currency] ??= round($this->toAud($row), 6);
            }
        }

        return $rates;
    }

    /** Newest first. */
    private function since(int $workspaceId, CarbonImmutable $from, int $page, string $what = 'Invoice'): array
    {
        return $this->call($workspaceId, 'GET', ['query' => ['where' => "Date>=DateTime({$from->format('Y,m,d')})", ...($what === 'Invoice' ? ['Statuses' => 'AUTHORISED,PAID'] : []), 'order' => 'Date DESC', 'page' => $page]], "{$what}s")["{$what}s"] ?? [];
    }

    /** Xero gives how much of the currency one AUD buys. The organisation has to keep its books in AUD. */
    private function toAud(array $row): float
    {
        $currency = $row['CurrencyCode'] ?? 'AUD';
        $rate = (float) ($row['CurrencyRate'] ?? ($currency === 'AUD' ? 1 : 0));
        if ($currency === 'AUD' && abs($rate - 1) > 0.000001) {
            throw new ConnectorException('The Xero organisation does not keep its books in AUD, so its figures cannot be used.');
        }

        return $rate > 0 ? 1 / $rate : throw new ConnectorException("Xero gave no exchange rate for an invoice in $currency.");
    }

    /** Looks first: an answer can have been lost, and a number that Xero already uses must never be overwritten. */
    private function create(int $workspaceId, string $number, string $reference, array $data): array
    {
        ServiceConnections::ensureLive();
        foreach ($this->call($workspaceId, 'GET', ['query' => ['InvoiceNumbers' => $number]])['Invoices'] ?? [] as $existing) {
            // Bills have no reference in Xero, but nothing else uses their kind of number.
            if (($existing['Reference'] ?? null) === $reference || ($data['Type'] === 'ACCPAY' && ($existing['Type'] ?? null) === 'ACCPAY')) {
                return $existing;
            }
            if (! in_array($existing['Status'] ?? null, ['DELETED', 'VOIDED'], true)) {
                throw new ConnectorException("Xero already has an invoice with number $number. Nothing was changed there.");
            }
        }
        $saved = $this->call($workspaceId, 'PUT', ['json' => ['Invoices' => [[...$data, 'InvoiceNumber' => $number, 'Reference' => $reference, 'Status' => 'DRAFT']]], 'key' => hash('sha256', "$workspaceId $reference")])['Invoices'][0] ?? [];

        return filled($saved['InvoiceID'] ?? null) ? $saved : throw new ConnectorException('Xero did not confirm the invoice. Look in Xero before you try again.');
    }

    /** Whether the contact of a client is in Xero, by its ID or its exact name. */
    public function knowsContact(int $workspaceId, string $contact): bool
    {
        $answer = Str::isUuid($contact) ? $this->call($workspaceId, 'GET', [], 'Contacts/'.$contact) : $this->call($workspaceId, 'GET', ['query' => ['where' => 'Name=="'.str_replace(['\\', '"'], '', $contact).'"']], 'Contacts');

        return ($answer['Contacts'] ?? []) !== [];
    }

    private function call(int $workspaceId, string $method, array $options, string $what = 'Invoices'): array
    {
        $connection = $this->connections->require(Provider::Xero, $workspaceId);
        try {
            $response = $this->connections->withToken(Provider::Xero, fn (string $token) => Http::withToken($token)->acceptJson()->timeout(40)->connectTimeout(10)
                ->withHeaders(array_filter(['xero-tenant-id' => $connection->setting('tenant_id'), 'Idempotency-Key' => $options['key'] ?? null]))
                ->withQueryParameters($options['query'] ?? [])->send($method, self::API.$what, isset($options['json']) ? ['json' => $options['json']] : []), reads: $method === 'GET');
        } catch (ConnectionException) {
            throw new ConnectorException($method === 'GET' ? 'Xero did not answer. Try again later.' : 'Xero did not answer. Look in Xero before you try again.');
        }
        if ($response->successful()) {
            return (array) $response->json();
        }
        $reason = $response->json('Elements.0.ValidationErrors.0.Message');

        throw new ConnectorException(match ($response->status()) {
            400 => 'Xero refused this: '.Str::limit(is_string($reason) ? $reason : 'the details are not valid', 200),
            401 => 'Xero no longer accepts the connection. Connect Xero again.',
            403 => 'Xero refused access. Check that the organisation is still connected and that the account may see its invoices.',
            404 => 'Xero could not find this.',
            429 => 'Xero is busy. Try again in a minute.',
            default => "Xero could not do this (error {$response->status()}).",
        });
    }

    /** Xero writes dates as /Date(1518685950940+0000)/. */
    private function date(?string $value): string
    {
        return preg_match('~/Date\((\d+)~', (string) $value, $match) ? CarbonImmutable::createFromTimestampMs((int) $match[1])->toDateString() : ($value ? CarbonImmutable::parse($value)->toDateString() : now()->toDateString());
    }
}
