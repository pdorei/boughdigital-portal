<?php

namespace App\Services\Money;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Workspace;
use App\Models\WriterInvoice;
use App\Models\XeroRecord;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\XeroService;
use App\Services\People\WriterService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Income and bills that only exist in Xero, in AUD without tax, less credit notes. What the portal
 * already counts itself is marked and left out of every total.
 */
class XeroLedger
{
    public function __construct(private XeroService $xero, private WriterService $writers) {}

    /**
     * This year and the one before, so years can be compared.
     *
     * @return int records read
     *
     * @throws ConnectorException
     */
    public function sync(Workspace $workspace): int
    {
        $from = CarbonImmutable::now()->startOfYear()->subYear();
        $rows = $this->xero->ledger($workspace->id, $from);
        $ours = Invoice::query()->whereBelongsTo($workspace)->whereNotNull('xero_id')->pluck('xero_id')->concat(WriterInvoice::query()->whereBelongsTo($workspace)->whereNotNull('xero_id')->pluck('xero_id'))->flip();
        $numbers = Invoice::query()->whereBelongsTo($workspace)->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid])->pluck('number')->flip();
        $writers = $this->writers->writers($workspace)->pluck('name')->map(fn ($name) => mb_strtolower($name))->flip();
        $stamp = ['workspace_id' => $workspace->id, 'created_at' => now(), 'updated_at' => now()];
        $rows = array_map(fn (array $row) => [...$stamp, ...$row, 'in_portal' => isset($ours[$row['xero_id']]) || ($row['kind'] === 'income' ? $row['subtotal'] >= 0 && isset($numbers[(string) $row['number']])
            // A bill from a writer is already in the costs as writer pay.
            : str_starts_with((string) $row['number'], 'PORTAL-WRITER-') || isset($writers[mb_strtolower((string) $row['contact'])]))], $rows);

        DB::transaction(function () use ($workspace, $from, $rows): void {
            foreach (array_chunk($rows, 500) as $part) {
                XeroRecord::query()->toBase()->upsert($part, ['workspace_id', 'xero_id'], ['kind', 'number', 'contact', 'date', 'currency', 'subtotal', 'amount_aud', 'in_portal', 'updated_at']);
            }
            // Voided or deleted in Xero since the last time.
            XeroRecord::query()->whereBelongsTo($workspace)->where('date', '>=', $from->toDateString())->whereNotIn('xero_id', array_column($rows, 'xero_id'))->delete();
        });

        return count($rows);
    }

    /** @return array<int, float> month number => AUD */
    public static function byMonth(Workspace $workspace, string $kind, int $year): array
    {
        return self::rows($workspace, $kind)->whereYear('date', $year)->toBase()->selectRaw('extract(month from date)::int as month_number, sum(amount_aud) as total')->groupBy('month_number')->pluck('total', 'month_number')->map(fn ($total) => (float) $total)->all();
    }

    public static function between(Workspace $workspace, string $kind, string $from, string $to): float
    {
        return (float) self::rows($workspace, $kind)->whereBetween('date', [$from, $to])->sum('amount_aud');
    }

    /** @return Collection<string, float> contact => AUD */
    public static function byContact(Workspace $workspace, string $kind, int $year): Collection
    {
        return self::rows($workspace, $kind)->whereYear('date', $year)->toBase()->selectRaw("coalesce(contact, 'Not named') as name, sum(amount_aud) as total")->groupBy('name')->pluck('total', 'name')->map(fn ($total) => (float) $total);
    }

    public static function rows(Workspace $workspace, string $kind)
    {
        return XeroRecord::query()->whereBelongsTo($workspace)->where('kind', $kind)->where('in_portal', false);
    }
}
