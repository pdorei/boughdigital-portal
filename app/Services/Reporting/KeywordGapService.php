<?php

namespace App\Services\Reporting;

use App\Jobs\Connectors\FindKeywordGap;
use App\Jobs\Connectors\ReadSemrush;
use App\Models\Client;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushData;
use App\Services\Semrush\SemrushException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Asks Semrush which keywords competitors rank for and the client does not, and which ones belong to a topic. They join the keyword database. */
class KeywordGapService
{
    /** Keywords per search. Each one costs units. */
    public const LIMIT = 100;

    /** Ideas around one topic. */
    public const IDEAS = 30;

    /** Semrush compares five domains at most, the client included. */
    private const AT_ONCE = 4;

    private const COMPETITORS = 10;

    public function __construct(private SemrushClient $semrush, private PositionCheckService $positions) {}

    /** What the search needs and costs, for the page. Null when Semrush is not connected. */
    public function offer(Client $client): ?array
    {
        return $this->semrush->isConfigured() ? ['competitors' => $this->competitors($client), 'cost' => SemrushClient::GAP_COST * self::LIMIT * max(1, (int) ceil(count($this->competitors($client)) / self::AT_ONCE)), 'sync_cost' => $this->positions->cost(), 'ideas_cost' => SemrushClient::IDEA_COST * self::IDEAS, 'remaining' => $this->semrush->remaining(), 'has_website' => filled($client->website_url)] : null;
    }

    public function request(Client $client, User $user): void
    {
        abort_unless($user->hasPermission('reporting.performance.update', $client->workspace_id) && $user->can('view', $client), 403);
        $offer = $this->offer($client);
        $problem = match (true) {
            $offer === null => 'Semrush is not connected.',
            $this->semrush->blocked() !== null => $this->semrush->blocked(),
            ! $offer['has_website'] => 'Add the website of the client first.',
            ! $offer['competitors'] => 'Add a competitor with a website to the client first.',
            $offer['remaining'] < $offer['cost'] => 'The monthly Semrush limit is used up.',
            default => null,
        };
        if ($problem) {
            throw ValidationException::withMessages(['gap' => $problem]);
        }
        FindKeywordGap::dispatch($client->workspace_id, $client->id, $user->id);
    }

    /** Reads everything the client ranks for now, instead of at the next scheduled check; or finds ideas around a topic. */
    public function read(Client $client, User $user, ?string $topic = null): void
    {
        abort_unless($user->hasPermission('reporting.performance.update', $client->workspace_id) && $user->can('view', $client), 403);
        $offer = $this->offer($client);
        $problem = match (true) {
            $offer === null => 'Semrush is not connected.',
            $this->semrush->blocked() !== null => $this->semrush->blocked(),
            $topic === null && ! $offer['has_website'] => 'Add the website of the client first.',
            $offer['remaining'] < $offer[$topic === null ? 'sync_cost' : 'ideas_cost'] => 'The monthly Semrush limit is used up.',
            default => null,
        };
        if ($problem) {
            throw ValidationException::withMessages(['semrush' => $problem]);
        }
        ReadSemrush::dispatch($client->workspace_id, $client->id, $user->id, $topic);
    }

    /**
     * Keywords around a topic join the keyword database. Nobody follows them until somebody chooses to.
     *
     * @return int new keywords
     */
    public function ideas(Client $client, User $user, string $topic): int
    {
        $rows = array_filter($this->semrush->ideas($topic, SemrushClient::database($client->country), self::IDEAS), fn ($row) => $row['keyword'] !== '');

        return DB::transaction(fn () => array_sum(array_map(fn (array $row) => $this->positions->remember($client, $row, $user, mb_substr($topic, 0, 120))->wasRecentlyCreated ? 1 : 0, $rows)));
    }

    /**
     * @return int new keywords
     *
     * @throws SemrushException
     */
    public function find(Client $client, User $user): int
    {
        $competitors = $this->competitors($client);
        if (! $competitors || ! $client->website_url) {
            return 0;
        }
        $new = 0;
        foreach (array_chunk($competitors, self::AT_ONCE) as $group) {
            $new += $this->save($client, $user, $this->semrush->gap($client->website_url, $group, SemrushClient::database($client->country), self::LIMIT));
        }

        return $new;
    }

    private function save(Client $client, User $user, array $rows): int
    {
        return DB::transaction(function () use ($client, $user, $rows) {
            $new = 0;
            foreach ($rows as $row) {
                $keyword = TrackedKeyword::query()->firstOrNew(['client_id' => $client->id, 'keyword' => mb_substr($row['keyword'], 0, 200)], ['workspace_id' => $client->workspace_id, 'created_by' => $user->id, 'is_tracked' => false]);
                $new += $keyword->exists ? 0 : 1;
                $figures = array_filter(['volume' => $row['volume'], 'cpc' => $row['cpc'], 'difficulty' => $row['difficulty']], fn ($value) => $value !== null);
                $keyword->fill([...$figures, 'competitor_positions' => [...$keyword->competitor_positions ?? [], ...$row['positions']]]);
                if (! $keyword->exists) {
                    $keyword->from_semrush = true;
                }
                SemrushData::received($keyword, [...array_keys($figures), ...array_map(fn (string $domain) => "at:$domain", array_keys($row['positions'])), ...$keyword->from_semrush ? ['keyword'] : []])->save();
            }

            return $new;
        });
    }

    /** @return list<string> in the order they were added */
    public function competitors(Client $client): array
    {
        return $client->competitors()->whereNotNull('competitor_domain')->where('competitor_domain', '!=', '')->orderBy('id')->pluck('competitor_domain')
            ->map(fn ($domain) => SemrushClient::host($domain))->unique()->reject(fn ($domain) => $domain === SemrushClient::host((string) $client->website_url))->take(self::COMPETITORS)->values()->all();
    }
}
