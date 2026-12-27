<?php

namespace App\Services\Integrations;

use App\Enums\PlatformIntegrationProvider as Provider;
use App\Services\Ai\AiService;
use App\Services\Auth\GoogleSignInService;
use App\Services\Connectors\ServiceConnections;
use App\Services\Messaging\OutboundMail;
use App\Services\Notifications\NotificationCopies;
use App\Services\Semrush\SemrushClient;

/** What each outside service does in the portal today. */
class IntegrationStatusService
{
    public function __construct(private AiService $ai, private SemrushClient $semrush, private ServiceConnections $connections, private PlatformIntegrationService $platform) {}

    /** @return list<array{name: string, status: string, detail: string}> */
    public function all(): array
    {
        $row = fn (string $name, string $status, string $detail) => compact('name', 'status', 'detail');
        // Connected only after the service answered, and not while its last answer was a problem.
        $state = function (bool $on, ?Provider $provider): string {
            $connection = $provider ? $this->platform->get($provider) : null;

            return match (true) {
                ! $on => 'not_connected',
                filled($connection?->last_error) => 'problem',
                $connection && ! ServiceConnections::usesOAuth($provider) && ! $connection->last_success_at && ! $connection->last_tested_at => 'untested',
                default => 'connected',
            };
        };
        $either = fn (string $name, bool $on, string $with, string $without, ?Provider $provider = null) => $row($name, $state($on, $provider), $on ? $with : $without);
        $google = fn (string $name, string $scope, string $with, string $without) => $either($name, $this->connections->owner(Provider::Google) !== null && $this->connections->allows($scope), $with, $without, Provider::Google);
        $service = fn (string $name, Provider $provider, string $with, string $without) => $either($name, $this->connections->owner($provider) !== null, $with, $without, $provider);

        return [
            $row('Claude', $state($this->ai->isAvailable(), Provider::Anthropic), 'Briefs, scoring, triage, proposal pages and Ask Bough. Without it, people do these steps by hand.'),
            $row('Client email', OutboundMail::isLive() ? 'connected' : 'dry_run', OutboundMail::isLive() ? 'Approved emails are sent.' : 'Emails are recorded as simulated. Nothing is sent.'),
            $row('Google sign-in', GoogleSignInService::isConfigured() ? 'connected' : 'not_connected', 'Staff sign-in. Needs a client ID, secret and Workspace domain in the environment.'),
            $google('Gmail', 'gmail.readonly', 'New mail of the shared mailbox arrives in the inbox.', 'Mail is added by hand or through the client portal.'),
            $google('Google Docs and Drive', 'drive.file', 'Briefs and texts can be made into a Google Doc.', 'Documents can be linked.'),
            $google('Google Sheets', 'spreadsheets', 'Tracker sheets of clients are kept in step with their calendar.', 'Tracker links are only recorded.'),
            $google('Google Analytics and Search Console', 'analytics.readonly', 'Read every day for each client with a property.', 'Performance figures come from imported files.'),
            $google('Google Business Profile', 'business.manage', 'Reviews are read every day.', 'Reviews are added by hand.'),
            $row('Semrush', $state($this->semrush->isConfigured(), Provider::Semrush), $this->semrush->isConfigured() ? number_format($this->semrush->remaining()).' units left this month. Keyword positions and figures for leads.' : 'Keyword positions come from imported files. Needs an API key under Connections.'),
            $service('Google Places', Provider::GooglePlaces, 'The lead finder can search.', 'The lead finder has a dry run only.'),
            $service('Xero', Provider::Xero, 'Issued invoices can be put in Xero as drafts, and payments are read back.', 'Invoices stay in the portal.'),
            $service('WhatsApp', Provider::WhatsApp, 'Messages arrive in the inbox; replies need the Team Leader\'s approval.', 'Messages are added to the inbox by hand.'),
            $row('Slack', $state(NotificationCopies::slackAvailable(), Provider::Slack), 'Copies of notifications for staff who ask for them. Needs a webhook address under Connections.'),
            $row('WordPress', 'per_client', 'Drafts can be put on the site of a client whose user name and application password are saved. A VA publishes there and records the live URL.'),
        ];
    }
}
