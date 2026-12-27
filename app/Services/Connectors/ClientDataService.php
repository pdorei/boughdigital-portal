<?php

namespace App\Services\Connectors;

use App\Enums\ActivityEvent;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationStatus;
use App\Models\ClientIntegration;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Semrush\PositionTrackingService;
use App\Services\Semrush\SemrushClient;
use Illuminate\Contracts\Cache\LockTimeoutException;

/** Brings what a client connected up to date, and notes on the connection when that worked or why it did not. */
class ClientDataService
{
    /** Read once a day; the tracker sheet is looked at more often. */
    public const FIGURES = [IntegrationProvider::GoogleAnalytics, IntegrationProvider::GoogleSearchConsole, IntegrationProvider::GoogleBusiness];

    /** One reading of a campaign brings every day since the last one. */
    private const CAMPAIGN_DAYS = 7;

    public function __construct(private SearchFiguresService $figures, private TrackerSheetService $sheets, private PositionTrackingService $tracking, private SemrushClient $semrush, private ActivityLogger $activity) {}

    public static function supports(IntegrationProvider $provider): bool
    {
        return in_array($provider, [IntegrationProvider::GoogleSheet, IntegrationProvider::Semrush], true) || in_array($provider, self::FIGURES, true);
    }

    /** @param list<IntegrationProvider> $providers */
    public function refreshAll(Workspace $workspace, array $providers): void
    {
        ClientIntegration::query()->whereBelongsTo($workspace)->whereIn('provider', $providers)->where('status', '!=', IntegrationStatus::Disconnected)->whereNotNull('credentials')
            ->whereHas('client', fn ($query) => $query->where('status', '!=', 'archived'))->with('client')->orderBy('id')->each(fn (ClientIntegration $integration) => $this->refresh($integration));
    }

    /** Position Tracking campaigns not read for a week. After a problem it is tried again the next day, because each try can cost units. */
    public function readCampaigns(Workspace $workspace): void
    {
        if (! $this->semrush->isConfigured() || $this->semrush->blocked()) {
            return;
        }
        ClientIntegration::query()->whereBelongsTo($workspace)->where('provider', IntegrationProvider::Semrush)->where('status', '!=', IntegrationStatus::Disconnected)->whereNotNull('credentials')
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subDays(self::CAMPAIGN_DAYS)))->where(fn ($query) => $query->where('status', '!=', IntegrationStatus::Error)->orWhere('updated_at', '<', now()->subDay()))
            ->whereHas('client', fn ($query) => $query->where('status', '!=', 'archived'))->with('client.workspace')->orderBy('id')->get()->each(fn (ClientIntegration $integration) => $this->refresh($integration));
    }

    public function refresh(ClientIntegration $integration): bool
    {
        $reference = (string) ($integration->credentials['reference'] ?? '');
        try {
            $result = match ($integration->provider) {
                IntegrationProvider::GoogleAnalytics => $this->figures->analytics($integration->client, $reference),
                IntegrationProvider::GoogleSearchConsole => $this->figures->searchConsole($integration->client, $reference),
                IntegrationProvider::GoogleBusiness => $this->figures->reviews($integration->client, $reference),
                IntegrationProvider::GoogleSheet => $this->sheets->sync($integration),
                IntegrationProvider::Semrush => $this->tracking->read($integration),
            };
        } catch (LockTimeoutException) {
            return false;
        } catch (ConnectorException $exception) {
            $this->changed($integration, $exception->getMessage());
            $integration->forceFill(['status' => IntegrationStatus::Error, 'last_error' => mb_substr($exception->getMessage(), 0, 500), 'updated_at' => now()])->save();

            return false;
        }
        if (is_array($result) && $result['added'] + $result['updated']) {
            $this->activity->log(ActivityEvent::TrackerSynced, $integration->client->workspace, null, $integration, ['name' => $integration->client->name, 'added' => $result['added'], 'updated' => $result['updated']], 'google_sheet');
        }
        $this->changed($integration, null);
        $integration->forceFill(['status' => IntegrationStatus::Connected, 'last_used_at' => now(), 'last_verified_at' => now(), 'last_error' => is_array($result) ? (implode(' ', $result['problems']) ?: null) : null])->save();

        return true;
    }

    /** The history gets the moment a connection broke or worked again, not every reading. */
    private function changed(ClientIntegration $integration, ?string $problem): void
    {
        if (($integration->status === IntegrationStatus::Error) !== ($problem !== null)) {
            $this->activity->log(ActivityEvent::IntegrationChecked, $integration->client->workspace, null, $integration, ['name' => $integration->displayName(), 'provider' => $integration->provider->value, 'ok' => $problem === null, 'message' => $problem ?? 'It works.', 'test' => false], $integration->provider->value);
        }
    }
}
