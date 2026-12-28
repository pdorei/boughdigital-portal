<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkApiException;
use Illuminate\Support\Facades\Cache;

/**
 * The Connects balance shown before a proposal is sent. Upwork tells the balance when the key may read it; otherwise
 * the figure a person typed in Search settings counts. The API does not tell what a job costs, so the person who
 * sends enters the number Upwork shows on the job.
 */
class UpworkConnects
{
    /** docs: query connectsSummary :8648, permission "Ad Credits and Connects Information - Read-Only Access" :8663. */
    public const QUERY = 'query connectsBalance { connectsSummary { connectsBalance } }';

    public const SCHEMA = ['Query' => ['connectsSummary'], 'ConnectsSummaryResult' => ['connectsBalance']];

    private const CACHE = 'upwork:connects-balance';

    public function __construct(private GraphqlUpworkClient $client, private UpworkSchemaCheck $schema, private UpworkPermissions $permissions, private PlatformIntegrationService $integrations, private UpworkSettingsService $settings) {}

    /** One counted call, and one more when these fields were not checked yet. Without an answer the typed balance is used, so this never stops anybody. */
    public function refresh(): void
    {
        $this->forget();
        if (UpworkDriver::usesFixtures() || ! $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected() || $this->permissions->isMissing('connects')) {
            return;
        }
        try {
            if ($this->schema->lockReason('connects') !== null) {
                return;
            }
            $balance = data_get($this->client->post(self::QUERY, [], 'connects'), 'connectsSummary.connectsBalance');
            $this->client->pullWarnings();
        } catch (UpworkApiException) {
            return;
        }
        if (is_numeric($balance)) {
            Cache::put(self::CACHE, (int) $balance, now()->addMinutes(UpworkApplyService::TOKEN_TTL_MINUTES));
        }
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE);
    }

    /** @return array{amount: ?int, source: ?string} source: "upwork" just now, "typed" by a person, or null when unknown */
    public function balance(): array
    {
        if (($live = Cache::get(self::CACHE)) !== null) {
            return ['amount' => (int) $live, 'source' => 'upwork'];
        }
        $typed = $this->settings->get('bidding.connects_balance');

        return ['amount' => $typed === null ? null : (int) $typed, 'source' => $typed === null ? null : 'typed'];
    }
}
