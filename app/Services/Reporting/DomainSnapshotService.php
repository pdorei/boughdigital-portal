<?php

namespace App\Services\Reporting;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\ClientSync;
use App\Models\DomainSnapshot;
use App\Models\Workspace;
use App\Services\Delivery\ActionPlanService;
use App\Services\Platform\PortalDefaults;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushException;
use Illuminate\Support\Facades\Log;

/** One line a month for each client and competitor domain, so months can be compared. For staff only. */
class DomainSnapshotService
{
    public const SOURCE = 'snapshots';

    private const FIGURES = ['traffic', 'keywords', 'authority', 'backlinks', 'referring_domains'];

    private const MONTHS = 13;

    public function __construct(private SemrushClient $semrush, private KeywordGapService $gap, private ActionPlanService $plans) {}

    /**
     * Whatever is still missing for this month. Safe to run every day.
     *
     * @return int domains added
     */
    public function takeMissing(Workspace $workspace): int
    {
        $today = $this->plans->today($workspace);
        // At the end of a month its first lines are removed again (see ProviderRetention). They are not bought twice.
        if (! $this->semrush->isConfigured() || $this->semrush->blocked() || $today->day > 28) {
            return 0;
        }
        $month = $today->startOfMonth()->toDateString();
        $added = 0;
        foreach (Client::query()->whereBelongsTo($workspace)->where('status', ClientStatus::Active)->whereNotNull('website_url')->where('website_url', '!=', '')->orderBy('id')->get() as $client) {
            $sync = ClientSync::query()->firstOrNew(['client_id' => $client->id, 'source' => self::SOURCE], ['workspace_id' => $client->workspace_id]);
            try {
                $new = $this->take($client, $month);
                $added += $new;
                if ($new || $sync->error) {
                    $sync->fill(['synced_at' => now(), 'error' => null])->save();
                }
            } catch (SemrushException $exception) {
                $sync->fill(['error' => mb_substr($exception->getMessage(), 0, 300)])->save();
                if ($exception->stopsEverything()) {
                    Log::warning('Monthly domain figures were not read.', ['client_id' => $client->id, 'reason' => $exception->getMessage()]);

                    break;
                }
            }
        }

        return $added;
    }

    private function take(Client $client, string $month): int
    {
        $own = SemrushClient::host($client->website_url);
        $database = SemrushClient::database($client->country);
        $known = DomainSnapshot::query()->where('client_id', $client->id)->where('month', $month)->pluck('domain')->all();
        $new = 0;
        foreach (array_diff([$own, ...$this->gap->competitors($client)], $known) as $domain) {
            // Another client of the workspace can have the same competitor. That answer is used again.
            $same = DomainSnapshot::query()->where('workspace_id', $client->workspace_id)->where('month', $month)->where('domain', $domain)->where('database', $database)->first();
            $figures = $same ? $same->only(self::FIGURES) : [...$this->semrush->overview($domain, $database), ...$this->semrush->backlinks($domain)];
            $branded = $domain === $own && $figures['traffic'] ? $this->semrush->brandedShare($domain, $database) : null;
            DomainSnapshot::query()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'domain' => $domain, 'is_client' => $domain === $own, 'month' => $month, 'database' => $database, 'branded_share' => $branded, ...$figures]);
            $new++;
        }

        return $new;
    }

    /** The newest month of each domain beside the month before it. A big step is marked. */
    public function forStaff(Client $client): array
    {
        $rows = DomainSnapshot::query()->where('client_id', $client->id)->where('month', '>=', now()->startOfMonth()->subMonths(self::MONTHS)->toDateString())->orderBy('month')->get();
        $mark = PortalDefaults::get('snapshot_change_percent');
        $current = [SemrushClient::host((string) $client->website_url), ...$this->gap->competitors($client)];

        return [
            'mark_percent' => $mark,
            'problem' => ClientSync::query()->whereBelongsTo($client)->where('source', self::SOURCE)->value('error'),
            'domains' => $rows->whereIn('domain', $current)->groupBy('domain')->map(function ($months, string $domain) use ($mark) {
                $last = $months->last();
                // Only the month directly before: two months apart is not month on month.
                $before = $months->first(fn ($row) => $row->month->equalTo($last->month->copy()->subMonth()) && $row->database === $last->database);
                $changes = [];
                foreach (self::FIGURES as $figure) {
                    $percent = $before?->$figure && $last->$figure !== null ? round(($last->$figure - $before->$figure) / $before->$figure * 100, 1) : null;
                    $changes[$figure] = ['percent' => $percent, 'marked' => $percent !== null && abs($percent) >= $mark];
                }

                return ['domain' => $domain, 'is_client' => $last->is_client, 'month' => $last->month->toDateString(), ...$last->only([...self::FIGURES, 'branded_share']), 'changes' => $changes,
                    'history' => $months->map(fn ($row) => ['month' => $row->month->format('Y-m'), 'traffic' => $row->traffic])->values()];
            })->sortBy(fn ($row) => [$row['is_client'] ? 0 : 1, -($row['traffic'] ?? 0)])->values(),
        ];
    }
}
