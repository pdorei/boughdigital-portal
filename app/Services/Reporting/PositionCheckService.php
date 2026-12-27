<?php

namespace App\Services\Reporting;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\ClientMetric;
use App\Models\ClientSync;
use App\Models\KeywordPosition;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Delivery\ActionPlanService;
use App\Services\Semrush\PositionTrackingService;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushData;
use App\Services\Semrush\SemrushException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Reads what a client ranks for from Semrush, as often as the retainer asks for. New keywords join the keyword database. Without a key nothing happens. */
class PositionCheckService
{
    /** Keywords read per check. A known keyword beyond them stays unmeasured, not "not ranking". */
    private const DEPTH = 500;

    public function __construct(private SemrushClient $semrush, private KeywordReportService $reports, private ActionPlanService $plans) {}

    /** @return int clients checked */
    public function checkDue(Workspace $workspace): int
    {
        if (! $this->semrush->isConfigured() || $this->semrush->blocked()) {
            return 0;
        }
        $today = $this->plans->today($workspace);
        $checked = 0;
        foreach (Client::query()->whereBelongsTo($workspace)->where('status', ClientStatus::Active)->whereNotNull('website_url')->with('commercial')->get() as $client) {
            $cadence = $this->reports->cadenceFor($client, $today);
            $last = KeywordPosition::query()->whereIn('tracked_keyword_id', $client->trackedKeywords()->select('id'))->max('date');
            $read = ClientSync::query()->whereBelongsTo($client)->where('source', 'semrush')->value('synced_at')?->setTimezone($today->getTimezone())->toDateString();
            if (! $cadence || (max((string) $last, (string) $read) > $today->subDays($cadence === 'weekly' ? 7 : 1)->toDateString())) {
                continue;
            }
            try {
                $this->read($client, $today->toDateString());
                $checked++;
            } catch (SemrushException $exception) {
                Log::warning('Keyword positions were not checked.', ['client_id' => $client->id, 'reason' => $exception->getMessage()]);
                if (! $exception->stopsEverything()) {
                    continue;
                }

                break;
            }
        }

        return $checked;
    }

    /** The most one check can use. */
    public function cost(): int
    {
        return SemrushClient::POSITION_COST * self::DEPTH;
    }

    /** @throws SemrushException */
    public function read(Client $client, ?string $date = null): void
    {
        $sync = ClientSync::query()->firstOrNew(['client_id' => $client->id, 'source' => 'semrush'], ['workspace_id' => $client->workspace_id]);
        try {
            $this->check($client, $date ?? $this->plans->today($client->workspace)->toDateString());
            $sync->fill(['synced_at' => now(), 'error' => null])->save();
        } catch (SemrushException $exception) {
            $sync->fill(['error' => mb_substr($exception->getMessage(), 0, 300)])->save();

            throw $exception;
        }
    }

    /** Adds a keyword to the database of a client, or brings its figures up to date. What a person entered as intent or topic stays. */
    public function remember(Client $client, array $row, ?User $user = null, ?string $topic = null): TrackedKeyword
    {
        $keyword = TrackedKeyword::query()->firstOrNew(['client_id' => $client->id, 'keyword' => mb_substr($row['keyword'], 0, 200)], ['workspace_id' => $client->workspace_id, 'created_by' => $user?->id, 'is_tracked' => false]);
        $figures = array_filter(['volume' => $row['volume'], 'cpc' => $row['cpc'], 'difficulty' => $row['difficulty'], 'url' => mb_strlen((string) ($row['url'] ?? '')) <= 500 ? ($row['url'] ?? null) : null, 'traffic_share' => $row['traffic_share'] ?? null,
            // What Semrush said before may be said again; what a person entered stays.
            'intent' => $keyword->intent && ! isset($keyword->semrush_fields['intent']) ? null : $row['intent']], fn ($value) => $value !== null);
        $keyword->fill([...$figures, 'cluster' => $keyword->cluster ?: $topic]);
        if (! $keyword->exists) {
            $keyword->from_semrush = true;
        }
        SemrushData::received($keyword, [...array_keys($figures), ...$keyword->from_semrush ? ['keyword'] : []])->save();

        return $keyword;
    }

    private function check(Client $client, string $date): void
    {
        $database = SemrushClient::database($client->country);
        $rows = array_filter($this->semrush->positions($client->website_url, $database, self::DEPTH), fn ($row) => $row['keyword'] !== '');
        $complete = count($rows) < self::DEPTH;
        $found = collect($rows)->sortBy('position')->unique('keyword')->keyBy(fn ($row) => mb_substr($row['keyword'], 0, 200));
        DB::transaction(function () use ($client, $date, $found, $complete): void {
            $found->each(fn (array $row) => $this->remember($client, $row));
            foreach ($client->trackedKeywords()->with(['positions' => fn ($query) => $query->where('date', '<=', $date)->orderByDesc('date')->limit(1)])->get() as $keyword) {
                $row = $found[$keyword->keyword] ?? null;
                if (! $row && ! $complete) {
                    continue;
                }
                if (! $row && $keyword->traffic_share !== null) {
                    $keyword->update(['traffic_share' => null]);
                }
                $position = $row && $row['position'] >= 1 && $row['position'] <= 100 ? $row['position'] : null;
                $last = $keyword->positions->first();
                // A Position Tracking campaign measures this keyword itself, for the right place and device.
                if ($last?->source === PositionTrackingService::SOURCE && $last->date->gt(now()->subDays(PositionTrackingService::FRESH_DAYS))) {
                    continue;
                }
                // Nobody follows this one: a line a month is enough while nothing moves.
                if (! $keyword->is_tracked && $last && $last->position === $position && $last->date->gt(now()->subDays(28))) {
                    continue;
                }
                KeywordPosition::query()->updateOrCreate(['tracked_keyword_id' => $keyword->id, 'date' => $date], ['workspace_id' => $client->workspace_id, 'position' => $position, 'source' => 'semrush']);
            }
        });
        $this->figures($client, $database, $date);
        $this->describe($client, $database);
    }

    /** Estimated visits and the number of ranking keywords: a year of history the first time, today's figure after that. */
    private function figures(Client $client, string $database, string $date): void
    {
        // Older months are removed with the rest after a while, and read again.
        $months = ClientMetric::query()->whereBelongsTo($client)->where('source', 'semrush')->where('date', '<', now()->subDays(45)->toDateString())->exists() ? [] : $this->semrush->history($client->website_url, $database);
        $now = $this->semrush->overview($client->website_url, $database);
        $rows = array_filter([...$months, $now['traffic'] === null ? null : ['date' => $date, 'traffic' => $now['traffic'], 'keywords' => (int) $now['keywords']]]);
        foreach ($rows as $row) {
            foreach (['estimated_traffic' => $row['traffic'], 'ranking_keywords' => $row['keywords']] as $metric => $value) {
                ClientMetric::query()->updateOrCreate(['client_id' => $client->id, 'date' => $row['date'], 'source' => 'semrush', 'metric' => $metric], ['workspace_id' => $client->workspace_id, 'value' => $value]);
            }
        }
    }

    /** Followed keywords the client does not rank for still get their searches, difficulty and intent. */
    private function describe(Client $client, string $database): void
    {
        $words = $client->trackedKeywords()->where('is_tracked', true)->whereNull('volume')->orderBy('id')->limit(100)->pluck('keyword')->all();
        foreach ($this->semrush->keywords($words, $database) as $row) {
            if (in_array($row['keyword'], $words, true)) {
                $this->remember($client, $row);
            }
        }
    }
}
