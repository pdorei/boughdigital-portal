<?php

namespace App\Services\Connectors;

use App\Enums\ActivityEvent;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationStatus;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Jobs\Connectors\ReadMailbox;
use App\Jobs\Connectors\ReadSearchFigures;
use App\Jobs\Connectors\ReadXeroLedger;
use App\Jobs\Connectors\ReadXeroPayments;
use App\Jobs\Connectors\SyncTrackerSheets;
use App\Jobs\Connectors\TakeDomainSnapshots;
use App\Jobs\Reporting\CheckKeywordPositions;
use App\Models\ActivityLog;
use App\Models\ClientIntegration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Semrush\SemrushClient;
use App\Services\Storage\StorageSettingsService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

/**
 * Tests a connection with the smallest question its service has, starts its
 * sync again and shows what happened to it. A test never sends, creates or
 * changes anything at the service; file storage writes one small file and
 * removes it. Upwork has its own tester.
 */
class ConnectionHealth
{
    /** What "Try again" runs. The other services have nothing to fetch: they work when somebody uses them. */
    private const SYNCS = ['google' => [ReadMailbox::class, SyncTrackerSheets::class, ReadSearchFigures::class], 'xero' => [ReadXeroPayments::class, ReadXeroLedger::class], 'semrush' => [CheckKeywordPositions::class, TakeDomainSnapshots::class]];

    /** Slack can only be written to, so there is nothing to ask it. */
    public const TESTS = ['anthropic', 'google', 'xero', 'whatsapp', 'google_places', 'semrush', 'mail', 'storage'];

    public function __construct(
        private PlatformIntegrationService $integrations, private ServiceConnections $connections, private GoogleApi $google, private XeroService $xero, private WhatsAppService $whatsapp, private PlacesSearch $places,
        private WordPressService $wordpress, private SemrushClient $semrush, private ClaudeClient $claude, private StorageSettingsService $storage, private ActivityLogger $activity,
    ) {}

    public static function canRetry(Provider $provider): bool
    {
        return isset(self::SYNCS[$provider->value]);
    }

    /** @return array{ok: bool, message: string} */
    public function test(Provider $provider, User $user): array
    {
        try {
            $message = $this->ask($provider);
        } catch (ConnectorException|ClaudeException $exception) {
            $problem = $exception->getMessage();
        }
        // A test of Google asks several services; one of them working again does not end the problem of another.
        $this->integrations->answered($provider, $problem ?? null, $user, $provider === Provider::Google ? 'test' : null);

        return ['ok' => ! isset($problem), 'message' => $problem ?? $message];
    }

    private function ask(Provider $provider): string
    {
        if ($provider === Provider::Anthropic) {
            return $this->claude->check();
        }
        if ($provider === Provider::Semrush) {
            return 'Semrush accepts the key. '.number_format($this->semrush->balance()).' API units are left on the account.';
        }
        if ($provider === Provider::Mail) {
            return $this->mail();
        }
        if ($provider === Provider::Storage) {
            ['ok' => $ok, 'message' => $message] = $this->storage->testConnection();

            return $ok ? 'Files can be saved, read and removed.' : throw new ConnectorException($message);
        }
        $workspace = $this->connections->owner($provider) ?? throw new ConnectorException($this->integrations->get($provider)->last_error ?? "{$provider->label()} is not connected.");

        return match ($provider) {
            Provider::Google => $this->google($workspace),
            Provider::Xero => $this->xero(),
            Provider::WhatsApp => $this->whatsapp->check($workspace),
            Provider::GooglePlaces => $this->places->check($workspace),
        };
    }

    /** The account, and each part of it that can be asked without knowing a client. */
    private function google(int $workspace): string
    {
        $account = $this->connections->identify(Provider::Google)['account_name'];
        $problems = [];
        foreach (['gmail.readonly' => 'https://gmail.googleapis.com/gmail/v1/users/me/profile', 'drive.file' => 'https://www.googleapis.com/drive/v3/about?fields=user', 'webmasters.readonly' => 'https://www.googleapis.com/webmasters/v3/sites'] as $scope => $url) {
            if (! $this->connections->allows($scope, $workspace)) {
                continue;
            }
            try {
                $this->google->call($workspace, $scope, 'GET', $url, waits: false);
            } catch (ConnectorException $exception) {
                $problems[] = $exception->getMessage();
            }
        }

        return $problems ? throw new ConnectorException(implode(' ', array_unique($problems))) : "Google answers for $account. Analytics, sheets and reviews are tested on the client.";
    }

    private function xero(): string
    {
        $now = $this->connections->identify(Provider::Xero);
        if ($now['tenant_id'] !== $this->integrations->get(Provider::Xero)->setting('tenant_id')) {
            throw new ConnectorException('Xero now answers for another organisation. Connect Xero again and choose the right one.');
        }

        return "Xero answers for {$now['account_name']}.";
    }

    /** Signs in to the mail server and leaves again. No email is sent. */
    private function mail(): string
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        if (! $transport instanceof SmtpTransport) {
            throw new ConnectorException('No mail server is set. Enter one in the server settings, or let Gmail send.');
        }
        try {
            $transport->start();
            $transport->stop();
        } catch (TransportExceptionInterface) {
            throw new ConnectorException('The mail server could not be reached or did not accept the sign-in. Check its address, port, user name and password in the server settings.');
        }

        return 'The mail server accepts the sign-in. No email was sent.';
    }

    /** Puts the sync of a service in the queue now. False when there is nothing to run. */
    public function retry(Provider $provider): bool
    {
        $workspaces = match (true) {
            ! self::canRetry($provider) => [],
            $provider === Provider::Semrush => $this->semrush->isConfigured() ? Workspace::query()->where('is_active', true)->orderBy('id')->pluck('id')->all() : [],
            default => array_filter([$this->connections->owner($provider)]),
        };
        foreach ($workspaces as $workspace) {
            foreach (self::SYNCS[$provider->value] as $job) {
                $job::dispatch($workspace);
            }
        }

        return $workspaces !== [];
    }

    public static function testsClient(IntegrationProvider $provider): bool
    {
        return in_array($provider, [IntegrationProvider::GoogleAnalytics, IntegrationProvider::GoogleSearchConsole, IntegrationProvider::GoogleBusiness, IntegrationProvider::GoogleSheet, IntegrationProvider::WordPress, IntegrationProvider::Xero, IntegrationProvider::Semrush], true);
    }

    /** @return array{ok: bool, message: string} */
    public function testClient(ClientIntegration $integration, User $user): array
    {
        try {
            $message = $this->askForClient($integration);
        } catch (ConnectorException $exception) {
            $problem = $exception->getMessage();
        }
        $integration->forceFill(['status' => isset($problem) ? IntegrationStatus::Error : IntegrationStatus::Connected, 'last_error' => isset($problem) ? mb_substr($problem, 0, 500) : null, 'last_tested_at' => now(), ...isset($problem) ? [] : ['last_verified_at' => now()]])->save();
        $this->activity->log(ActivityEvent::IntegrationChecked, $integration->client->workspace, $user, $integration, ['name' => $integration->displayName(), 'provider' => $integration->provider->value, 'ok' => ! isset($problem), 'message' => $problem ?? $message, 'test' => true]);

        return ['ok' => ! isset($problem), 'message' => $problem ?? $message];
    }

    private function askForClient(ClientIntegration $integration): string
    {
        $workspace = $integration->client->workspace_id;
        $access = $integration->credentials ?? [];
        $reference = trim((string) ($access['reference'] ?? ''));
        if ($reference === '') {
            throw new ConnectorException('Enter the link or ID first.');
        }
        $read = fn (string $scope, string $url, array $query = []) => $this->google->call($workspace, $scope, 'GET', $url, ['query' => $query], waits: false);

        switch ($integration->provider) {
            case IntegrationProvider::GoogleAnalytics:
                $read('analytics.readonly', 'https://analyticsdata.googleapis.com/v1beta/properties/'.rawurlencode(preg_replace('~^properties/~', '', $reference)).'/metadata');

                return 'The Analytics property can be read.';
            case IntegrationProvider::GoogleSearchConsole:
                if (($read('webmasters.readonly', 'https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($reference))['permissionLevel'] ?? null) === 'siteUnverifiedUser') {
                    throw new ConnectorException('The agency account is not a user of this property yet. Ask the client to add it in Search Console.');
                }

                return 'The Search Console property can be read.';
            case IntegrationProvider::GoogleBusiness:
                if (! preg_match('~^accounts/\d+/locations/\d+$~', $reference)) {
                    throw new ConnectorException('Enter the location as accounts/123/locations/456.');
                }
                $read('business.manage', "https://mybusiness.googleapis.com/v4/$reference/reviews", ['pageSize' => 1]);

                return 'The reviews of this location can be read.';
            case IntegrationProvider::GoogleSheet:
                $read('spreadsheets', 'https://sheets.googleapis.com/v4/spreadsheets/'.TrackerSheetService::sheetId($reference), ['fields' => 'properties.title']);

                return 'The sheet can be opened.';
            case IntegrationProvider::WordPress:
                return $this->wordpress->check($access);
            case IntegrationProvider::Xero:
                return $this->xero->knowsContact($workspace, $reference) ? 'Xero knows this contact.' : throw new ConnectorException('Xero has no contact with this name or ID. Correct it, or the next invoice makes a new contact.');
            case IntegrationProvider::Semrush:
                return 'The project can be read. Position Tracking campaigns: '.count($this->semrush->campaigns($reference)).'.';
            default:
                throw new ConnectorException('This connection is only recorded. There is nothing to test.');
        }
    }

    /**
     * What happened to a connection, newest first.
     *
     * @return list<array{at: ?string, who: ?string, what: string, message: ?string, ok: ?bool}>
     */
    public function history(Model $integration): array
    {
        return $integration->exists ? ActivityLog::query()->with('user:id,name')->where('entity_type', $integration::class)->where('entity_id', $integration->getKey())->latest('created_at')->latest('id')->limit(30)->get()->map(fn (ActivityLog $line) => [
            'at' => $line->created_at?->toISOString(), 'who' => $line->user?->name, 'ok' => $line->details['ok'] ?? null, 'message' => $line->details['message'] ?? null,
            'what' => match (true) {
                isset($line->details['ok']) => ($line->details['test'] ?? false) ? 'Tested' : ($line->details['ok'] ? 'Works again' : 'Stopped working'),
                (bool) ($line->details['disconnected'] ?? false) => 'Disconnected',
                default => ActivityEvent::labelFor($line->action),
            },
        ])->all() : [];
    }
}
