<?php

namespace App\Services\Semrush;

use App\Models\Client;
use App\Models\ClientIntegration;
use App\Models\KeywordPosition;
use App\Services\Delivery\ActionPlanService;
use App\Services\Reporting\PositionCheckService;
use Illuminate\Support\Facades\DB;

/**
 * Reads the daily positions of a client's Position Tracking campaign. The client's Semrush
 * connection holds the project, and the campaign when the project has more than one for the site.
 */
class PositionTrackingService
{
    public const SOURCE = 'semrush_tracking';

    /** While a campaign measured a keyword this recently, the general Semrush database does not overrule it. */
    public const FRESH_DAYS = 14;

    /** Keywords per reading. Each one costs units. */
    private const LIMIT = 200;

    /** One reading brings every day of this period, so nothing is gained by reading more often than weekly. */
    private const DAYS = 30;

    public function __construct(private SemrushClient $semrush, private PositionCheckService $positions, private ActionPlanService $plans) {}

    /**
     * @return int keywords read
     *
     * @throws SemrushException
     */
    public function read(ClientIntegration $integration): int
    {
        $client = $integration->client;
        $campaign = $this->campaign($client, $integration->credentials ?? []);
        if ($campaign['keywords'] === 0) {
            return 0;
        }
        $today = $this->plans->today($client->workspace);
        $rows = array_filter($this->semrush->trackedPositions($campaign['id'], $today->subDays(self::DAYS), $today, min(self::LIMIT, $campaign['keywords'])), fn ($row) => $row['keyword'] !== '' && $row['days']);
        DB::transaction(function () use ($client, $rows): void {
            foreach ($rows as $row) {
                $this->save($client, $row);
            }
        });

        return count($rows);
    }

    private function save(Client $client, array $row): void
    {
        $keyword = $this->positions->remember($client, $row);
        if ($keyword->wasRecentlyCreated) {
            // Somebody chose it for the campaign, so it is followed here too.
            SemrushData::own($keyword, [])->fill(['is_tracked' => true])->save();
        }
        // What a person imported for a day stays.
        $imported = KeywordPosition::query()->where('tracked_keyword_id', $keyword->id)->whereIn('source', ['import', SemrushData::FILE])->whereIn('date', array_keys($row['days']))->get()->map(fn ($position) => $position->date->toDateString())->flip();
        $stamp = ['workspace_id' => $client->workspace_id, 'tracked_keyword_id' => $keyword->id, 'source' => self::SOURCE, 'created_at' => now(), 'updated_at' => now()];
        $days = array_diff_key($row['days'], $imported->all());
        KeywordPosition::query()->toBase()->upsert(array_map(fn (string $date, ?int $position) => [...$stamp, 'date' => $date, 'position' => $position], array_keys($days), $days), ['tracked_keyword_id', 'date'], ['position', 'source', 'updated_at']);
    }

    /** The one campaign for the client's site. Between two, a person has to choose. */
    private function campaign(Client $client, array $setup): array
    {
        $campaigns = collect($this->semrush->campaigns((string) ($setup['reference'] ?? '')));
        if ($wanted = trim((string) ($setup['campaign'] ?? ''))) {
            return $campaigns->firstWhere('id', $wanted) ?? throw new SemrushException('This Semrush project has no Position Tracking campaign with that ID.');
        }
        $host = SemrushClient::host((string) $client->website_url);
        $found = $campaigns->filter(fn (array $row) => $host !== '' && SemrushClient::host($row['url']) === $host);

        return match ($found->count()) {
            1 => $found->first(),
            0 => throw new SemrushException('This Semrush project has no Position Tracking campaign for the website of the client.'),
            default => throw new SemrushException('This Semrush project has several campaigns for the website. Enter the ID of one: '.$found->take(5)->map(fn (array $row) => $row['id'].' ('.trim("{$row['engine']} {$row['device']}").')')->implode(', ').'.'),
        };
    }
}
