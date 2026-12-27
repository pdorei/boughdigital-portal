<?php

namespace App\Services\Money;

use App\Enums\ActivityEvent;
use App\Models\Client;
use App\Models\CostEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Models\XeroRecord;
use App\Services\Audit\ActivityLogger;
use Carbon\CarbonImmutable;

/** Costs besides writer pay: entered by month in AUD, and bills read from Xero. A bill that is in Xero should not be entered too. */
class CostService
{
    public function __construct(private ActivityLogger $activity) {}

    public function year(Workspace $workspace, User $user, int $year): array
    {
        $this->allow($user, $workspace);

        $bills = XeroLedger::rows($workspace, 'cost')->whereYear('date', $year)->get()->map(fn (XeroRecord $bill) => ['id' => "xero-$bill->id", 'category' => 'xero', 'description' => implode(', ', array_filter([$bill->contact, $bill->number])) ?: 'Bill', 'amount_aud' => $bill->amount_aud, 'month' => $bill->date->format('Y-m')]);

        return CostEntry::query()->whereBelongsTo($workspace)->whereYear('month', $year)->with(['client:id,name', 'article:id,title'])->orderBy('description')->get()->toBase()
            ->map(fn (CostEntry $entry) => [...$entry->only(['id', 'category', 'description', 'amount_aud']), 'for' => implode(': ', array_filter([$entry->client?->name, $entry->article?->title])) ?: null, 'month' => $entry->month->format('Y-m')])->concat($bills)->sortByDesc('month')->values()->all();
    }

    /** @return array<int, float> month number => AUD */
    public static function byMonth(Workspace $workspace, int $year): array
    {
        $bills = XeroLedger::byMonth($workspace, 'cost', $year);
        $entered = CostEntry::query()->whereBelongsTo($workspace)->whereYear('month', $year)->toBase()->selectRaw('extract(month from month)::int as number, sum(amount_aud) as total')->groupBy('number')->pluck('total', 'number');

        return array_filter(array_combine(range(1, 12), array_map(fn ($month) => (float) ($entered[$month] ?? 0) + ($bills[$month] ?? 0), range(1, 12))));
    }

    public function save(Workspace $workspace, User $user, array $data, ?int $id = null): CostEntry
    {
        $this->allow($user, $workspace, true);
        $entry = $id ? CostEntry::query()->whereBelongsTo($workspace)->findOrFail($id) : new CostEntry(['workspace_id' => $workspace->id, 'created_by' => $user->id]);
        if (array_key_exists('client_id', $data)) {
            $client = $data['client_id'] ? Client::query()->whereBelongsTo($workspace)->findOrFail($data['client_id']) : null;
            $article = $client && ($data['article_id'] ?? null) ? $client->articles()->findOrFail($data['article_id']) : null;
            $entry->fill(['client_id' => $client?->id, 'article_id' => $article?->id]);
        }
        $entry->fill(['month' => CarbonImmutable::parse($data['month'].'-01'), 'category' => $data['category'], 'description' => $data['description'], 'amount_aud' => $data['amount_aud']])->save();
        $this->activity->log(ActivityEvent::CostSaved, $workspace, $user, $entry, ['name' => $entry->description, 'month' => $data['month']]);

        return $entry;
    }

    public function delete(Workspace $workspace, User $user, int $id): void
    {
        $this->allow($user, $workspace, true);
        $entry = CostEntry::query()->whereBelongsTo($workspace)->findOrFail($id);
        $this->activity->log(ActivityEvent::CostDeleted, $workspace, $user, $entry, ['name' => $entry->description, 'month' => $entry->month->format('Y-m')]);
        $entry->delete();
    }

    /** Whoever sees income and costs sees these; whoever keeps the invoices keeps these too. */
    private function allow(User $user, Workspace $workspace, bool $change = false): void
    {
        abort_unless($user->hasPermission('money.revenue.view', $workspace) && (! $change || $user->hasPermission('money.invoices.update', $workspace)), 403);
    }
}
