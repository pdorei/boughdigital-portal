<?php

namespace App\Services\Connectors;

use App\Enums\ActivityEvent;
use App\Enums\EmailSource;
use App\Enums\LeadStatus;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Models\Lead;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Notifications\PortalNotifier;
use App\Services\Sales\LeadChecks;
use App\Services\Sales\LeadService;
use App\Services\Sales\ProposalService;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushException;
use App\Services\Web\PageUnavailable;
use App\Services\Web\WebsiteReader;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Finds businesses with Google Places. Google allows only the place ID to be
 * kept, so the name, the address and the reviews are used to choose and then
 * forgotten: what is saved as a lead is what the business says on its own site.
 */
class PlacesSearch
{
    private const FIELDS = 'places.id,places.websiteUri,places.rating,places.userRatingCount,nextPageToken';

    /** Pages on these are not the business's own site. */
    private const NO_SITE = '~^(https?://)?([\w-]+\.)*(facebook|instagram|linktr|linkedin|google|yelp|tiktok|youtube|x|twitter)\.(com|ee)(/|$)~i';

    public function __construct(private ServiceConnections $connections, private WebsiteReader $sites, private ActivityLogger $activity, private PortalNotifier $notifier, private SemrushClient $semrush, private ProposalService $proposals) {}

    /** @return array{found: int, added: int, known: int, without_site: int, unreadable: int, proposals: int, blocked: int, needs_admin: int} */
    public function run(Workspace $workspace, User $user, string $query, int $count, int $salesTypeId, bool $prepare = false): array
    {
        $places = $this->search($workspace->id, $query);
        $result = ['found' => count($places), 'added' => 0, 'known' => 0, 'without_site' => 0, 'unreadable' => 0, 'proposals' => 0, 'blocked' => 0, 'needs_admin' => 0];
        $checks = LeadChecks::for($workspace);
        $waiting = [];
        // Nobody is there to give a reason, so a search never admits what a check stops.
        $passes = function (array $lead) use ($checks, &$result, &$waiting): bool {
            $code = $checks->findings($lead, false)[0]['code'] ?? null;
            match ($code) {
                null => null,
                LeadChecks::BLOCKED => $result['blocked']++,
                LeadChecks::CLIENT => [$result['needs_admin']++, $waiting[] = LeadService::identity('', $lead['website'])],
                default => $result['known']++,
            };

            return $code === null;
        };
        $prepare = $prepare && $user->hasPermission('sales.proposals.create', $workspace);
        $candidates = [];
        // The strongest first: many reviews, then a good rating.
        usort($places, fn ($a, $b) => [$b['userRatingCount'] ?? 0, $b['rating'] ?? 0] <=> [$a['userRatingCount'] ?? 0, $a['rating'] ?? 0]);
        foreach ($places as $place) {
            $website = LeadService::normaliseWebsite($place['websiteUri'] ?? null);
            if (! $website || preg_match(self::NO_SITE, $website)) {
                $result['without_site']++;

                continue;
            }
            $identity = LeadService::identity('', $website);
            if (Lead::query()->whereBelongsTo($workspace)->where('place_id', $place['id'])->exists()) {
                $result['known']++;

                continue;
            }
            // Two branches with one website are one business.
            if (isset($candidates[$identity]) || ! $passes(['website' => $website])) {
                continue;
            }
            $candidates[$identity] = ['id' => $place['id'], 'website' => $website, 'reviews' => (int) ($place['userRatingCount'] ?? 0)];
        }
        foreach ($this->byTraffic($candidates, $count) as $identity => $place) {
            if ($result['added'] >= $count) {
                break;
            }
            $website = $place['website'];
            try {
                $site = $this->sites->read($website);
                ['email' => $email, 'form_url' => $form] = $this->sites->contact($site);
            } catch (PageUnavailable) {
                $result['unreadable']++;

                continue;
            }
            $company = $this->name(WebsiteReader::withoutAddresses($site['title']), $identity);
            if (! $passes(['company' => $company, 'website' => $website, 'email' => $email])) {
                continue;
            }
            $lead = Lead::query()->createOrFirst(['workspace_id' => $workspace->id, 'identity' => $identity], [
                'company' => $company, 'website' => $website, 'email' => $email, ...$email ? ['email_source' => EmailSource::Collected, 'email_source_note' => mb_substr($website, 0, 200), 'email_source_at' => now(), 'email_source_by' => $user->id] : [], 'place_id' => $place['id'], 'sales_type_id' => $salesTypeId, 'status' => LeadStatus::Queued, 'industry' => mb_substr($query, 0, 120),
                'organic_traffic' => $place['traffic'] ?? null, 'organic_keywords' => $place['keywords'] ?? null,
                ...isset($place['traffic']) || isset($place['keywords']) ? ['semrush_at' => now(), 'semrush_fields' => ['organic_traffic', 'organic_keywords']] : [],
                'owner_id' => $user->isSuperAdmin() ? null : $user->id, 'created_by' => $user->id, 'contact_form_url' => $form ? mb_substr($form, 0, 500) : null,
            ]);
            $result[$lead->wasRecentlyCreated ? 'added' : 'known']++;
            $checks->remember($identity, $email, 0);
            if ($prepare && $lead->wasRecentlyCreated) {
                $this->proposals->queue($lead, $user, automatic: true);
                $result['proposals']++;
            }
        }
        LeadChecks::askAdmin($workspace, $user, $waiting);
        $this->activity->log(ActivityEvent::LeadsImported, $workspace, $user, null, ['source' => 'google_places', 'created' => $result['added'], 'duplicates' => $result['known'], 'blocked' => $result['blocked'], 'needs_admin' => $result['needs_admin']]);
        $this->notifier->send($workspace->id, [$user->id], 'leads.found', "The search \"$query\" added {$result['added']} new leads".($result['known'] ? ", {$result['known']} were already known" : '').($result['blocked'] ? ", {$result['blocked']} may not be contacted" : '').($result['needs_admin'] ? ", {$result['needs_admin']} need an Admin" : '').($result['proposals'] ? '. Their proposal pages are being prepared' : '').'.', 'sales', $user->id.':'.now()->getTimestampMs());

        return $result;
    }

    /**
     * With Semrush the traffic counts as much as the reviews. Only twice as many
     * businesses as needed are looked up, because each one costs units.
     *
     * @param  array<string, array{id: string, website: string, reviews: int}>  $candidates  the best reviewed first
     */
    private function byTraffic(array $candidates, int $count): array
    {
        if (! $this->semrush->isConfigured() || $this->semrush->blocked()) {
            return $candidates;
        }
        $top = array_slice($candidates, 0, $count * 2, true);
        try {
            foreach ($top as $identity => $place) {
                $top[$identity] = [...$place, ...$this->semrush->overview($place['website'], SemrushClient::database(null))];
            }
        } catch (SemrushException) {
            // Without figures for everybody the order by reviews is the fair one. Figures already paid for are kept.
            return $top + $candidates;
        }
        // Logarithms, so that neither a huge number of reviews nor of visits decides alone.
        $strength = fn (array $place): float => log(1 + $place['reviews']) + log(1 + max(0, (int) ($place['traffic'] ?? 0)));
        uasort($top, fn ($a, $b) => $strength($b) <=> $strength($a));

        return $top + $candidates;
    }

    private function search(int $workspaceId, string $query): array
    {
        $key = $this->connections->require(Provider::GooglePlaces, $workspaceId)->credentials['api_key'];
        $places = [];
        $page = null;
        // Google gives at most three pages of twenty.
        for ($round = 0; $round < 3; $round++) {
            try {
                $response = $this->ask($key, self::FIELDS, array_filter(['textQuery' => $query, 'pageSize' => 20, 'pageToken' => $page]));
                $this->connections->note(Provider::GooglePlaces, null);
            } catch (ConnectorException $exception) {
                $this->connections->note(Provider::GooglePlaces, $exception->getMessage());

                throw $exception;
            }
            array_push($places, ...$response->json('places', []));
            if (! $page = $response->json('nextPageToken')) {
                break;
            }
        }

        return array_values(array_column($places, null, 'id'));
    }

    /** One place, and only its ID: the smallest question Google Places has. */
    public function check(int $workspaceId): string
    {
        $this->ask($this->connections->require(Provider::GooglePlaces, $workspaceId)->credentials['api_key'], 'places.id', ['textQuery' => 'cafe', 'pageSize' => 1]);

        return 'Google Places accepts the key.';
    }

    private function ask(string $key, string $fields, array $question): Response
    {
        try {
            $response = OutsideCall::send(fn () => Http::withHeaders(['X-Goog-Api-Key' => $key, 'X-Goog-FieldMask' => $fields])->acceptJson()->timeout(30)->connectTimeout(8)->post('https://places.googleapis.com/v1/places:searchText', $question));
        } catch (ConnectionException) {
            throw new ConnectorException('Google Places did not answer. Try again later.');
        }
        if ($response->failed()) {
            throw new ConnectorException(match (true) {
                in_array($response->status(), [401, 403], true) || $response->json('error.details.0.reason') === 'API_KEY_INVALID' => 'Google Places refused the key. Check that the Places API (New) is switched on and the key may use it.',
                $response->status() === 429 => 'Google Places reached its limit. Try again later, or raise the quota at Google.',
                default => "Google Places could not search (error {$response->status()}).",
            });
        }

        return $response;
    }

    /** "Pipes fixed today | Harbour Plumbing" is mostly the name behind the last mark; the domain is the way out. */
    private function name(string $title, string $host): string
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s+[|\x{2013}\x{2014}-]\s+/u', $title))));
        $domain = preg_replace('/[^a-z0-9]/', '', explode('.', $host)[0]);
        foreach ($parts as $part) {
            $plain = preg_replace('/[^a-z0-9]/', '', mb_strtolower($part));
            if ($plain !== '' && (str_contains($domain, $plain) || str_contains($plain, $domain))) {
                return mb_substr($part, 0, 200);
            }
        }

        return mb_substr($host, 0, 200);
    }
}
