<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkActivityClient;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkBudgetExceededException;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The schema-check lock. Before discovery or Apply use the API, the live
 * schema is checked for every type and field the code sends or reads; a
 * missing field locks that feature, with the reason shown on Connections,
 * instead of guessing.
 *
 * One introspection request (counted as "schema_check") covers every group;
 * the result is reused for schema_check_ttl_hours (24). Upwork's docs do not
 * mention introspection (UNVERIFIED): if Upwork refuses it, the check fails
 * and the features stay locked, saying so.
 *
 * Groups:
 * - discovery: search, job details and the connection test (fields cited on
 *   GraphqlUpworkClient).
 * - apply: createJobProposal and the identity lookup (UpworkProposalSubmitter::SCHEMA).
 * - connects: the Connects balance (UpworkConnects). Locks only itself.
 * - messages, outcomes, contracts: only when the server setting allows them
 *   (UpworkCapabilities). They lock only themselves, never the two above.
 *
 * Fixture mode makes no calls and needs no check.
 */
class UpworkSchemaCheck
{
    /** @var array<string, list<string>> */
    public const DISCOVERY = [
        'Query' => ['marketplaceJobPostingsSearch', 'marketplaceJobPosting', 'user'],
        'MarketplaceJobPostingsSearchFilter' => ['searchExpression_eq', 'searchTerm_eq', 'jobType_eq', 'experienceLevel_eq', 'locations_any', 'pagination_eq'],
        'Pagination' => ['after', 'first'],
        'PageInfo' => ['endCursor', 'hasNextPage'],
        'SearchTerm' => ['orTerms_any'],
        'MarketplaceJobPostingSearchConnection' => ['totalCount', 'edges', 'pageInfo'],
        'MarketplaceJobpostingSearchEdge' => ['node'],
        'MarketplaceJobPostingSearchResult' => [
            'id', 'ciphertext', 'title', 'description', 'publishedDateTime', 'experienceLevel', 'duration', 'amount',
            'hourlyBudgetMin', 'hourlyBudgetMax', 'skills', 'totalApplicants', 'applied', 'client',
        ],
        'MarketplaceJobPostingSearchClientInfo' => ['totalHires', 'totalReviews', 'totalSpent', 'location', 'verificationStatus', 'totalPostedJobs', 'totalFeedback'],
        'MarketPlaceJobSearchLocation' => ['country'],
        'Money' => ['rawValue', 'currency'],
        'MarketplaceJobPostingSearchSkill' => ['name', 'prettyName'],
        'MarketplaceJobPosting' => ['id', 'contractTerms', 'contractorSelection', 'clientCompanyPublic'],
        'MarketplaceContractTerms' => ['contractType'],
        'MarketplaceContractorSelection' => ['proposalRequirement'],
        'MarketplaceProposalRequirements' => ['screeningQuestions'],
        'MarketplaceQuestion' => ['question', 'sequenceNumber'],
        'MarketplacePublicCompanyInfo' => ['paymentVerification'],
        'PaymentVerificationResult' => ['status', 'paymentVerified'],
        'CurrentUser' => ['id', 'name'],
    ];

    public function __construct(
        private GraphqlUpworkClient $client,
        private PlatformIntegrationService $integrations,
    ) {}

    /**
     * @return array<string, array<string, list<string>>>
     */
    public static function groups(): array
    {
        return ['discovery' => self::DISCOVERY, 'apply' => UpworkProposalSubmitter::SCHEMA, 'connects' => UpworkConnects::SCHEMA, ...array_intersect_key(UpworkActivityClient::SCHEMA, array_flip(UpworkCapabilities::allowed()))];
    }

    /**
     * Why $group is locked, or null when it may be used. Runs the check (one
     * call) when the stored result is missing or older than the TTL.
     *
     * @throws UpworkRateLimitedException|UpworkAuthenticationException|UpworkBudgetExceededException when the check itself cannot be made
     */
    public function lockReason(string $group): ?string
    {
        if (UpworkDriver::usesFixtures()) {
            return null;
        }

        $result = $this->fresh() ?? $this->check();

        return $this->reasonFrom($result, $group);
    }

    /**
     * Why $group is locked, from the stored result only (no call). A missing
     * or stale result counts as locked.
     */
    public function storedLockReason(string $group): ?string
    {
        if (UpworkDriver::usesFixtures()) {
            return null;
        }

        $result = $this->fresh();

        return $result === null
            ? 'The Upwork schema has not been checked in the last '.config('upwork.schema_check_ttl_hours', 24).' hours.'
            : $this->reasonFrom($result, $group);
    }

    /**
     * Runs the check now and stores the result. Rate limits, authentication
     * failures and a used-up budget are rethrown (they say nothing about the
     * schema); any other API
     * failure is stored as a failed check.
     *
     * @return array<string, mixed>
     */
    public function check(): array
    {
        $groups = self::groups();
        $types = collect($groups)->flatMap(fn (array $fields) => array_keys($fields))
            ->reject(fn (string $type) => in_array($type, ['Query', 'Mutation'], true))
            ->unique()
            ->values();

        $result = ['checked_at' => now()->toISOString(), 'error' => null, 'groups' => []];

        try {
            $data = $this->client->post($this->query($types->all()), [], 'schema_check');
            $this->client->pullWarnings();
        } catch (UpworkRateLimitedException|UpworkAuthenticationException|UpworkBudgetExceededException $exception) {
            throw $exception;
        } catch (UpworkApiException $exception) {
            $data = null;
            $result['error'] = 'Upwork did not answer the schema check: '.Str::limit($exception->getMessage(), 200);
        }

        $found = $data === null ? [] : $this->foundFields($data, $types->all());

        foreach ($groups as $name => $expected) {
            $missing = [];

            foreach ($expected as $type => $fields) {
                foreach ($fields as $field) {
                    if (! in_array($field, $found[$type] ?? [], true)) {
                        $missing[] = $type.'.'.$field;
                    }
                }
            }

            $result['groups'][$name] = ['ok' => $data !== null && $missing === [], 'missing' => $data === null ? [] : $missing];
        }

        $this->integrations->putUpworkSetting('schema_check', $result);

        $locked = collect($result['groups'])->only(['discovery', 'apply'])->reject(fn (array $group) => $group['ok'])->keys();
        if ($locked->isNotEmpty()) {
            $this->integrations->recordProblem(PlatformIntegrationProvider::Upwork, 'Schema check: '.$locked->implode(' and ').' locked. '.($result['error'] ?? 'Missing: '.Str::limit(collect($result['groups'])->flatMap(fn (array $group) => $group['missing'])->unique()->implode(', '), 300)));
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fresh(): ?array
    {
        $stored = $this->integrations->get(PlatformIntegrationProvider::Upwork)->setting('schema_check');

        if (! is_array($stored) || ! isset($stored['checked_at'])) {
            return null;
        }

        $ttl = (int) config('upwork.schema_check_ttl_hours', 24);

        return CarbonImmutable::parse($stored['checked_at'])->gt(now()->subHours($ttl)) ? $stored : null;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function reasonFrom(array $result, string $group): ?string
    {
        $state = $result['groups'][$group] ?? null;

        if (is_array($state) && ($state['ok'] ?? false)) {
            return null;
        }

        if (filled($result['error'] ?? null)) {
            return Str::ucfirst($group).' is locked: '.$result['error'];
        }

        $missing = $state['missing'] ?? [];

        return Str::ucfirst($group).' is locked: the live Upwork schema is missing '.(implode(', ', array_slice($missing, 0, 8)) ?: 'expected fields')
            .(count($missing) > 8 ? ' and '.(count($missing) - 8).' more' : '').'.';
    }

    /**
     * One introspection query: the root operation types plus one aliased
     * __type per named type (fields for objects, inputFields for inputs).
     *
     * @param  list<string>  $types
     */
    private function query(array $types): string
    {
        $parts = ['__schema { queryType { fields(includeDeprecated: true) { name } } mutationType { fields(includeDeprecated: true) { name } } }'];

        foreach ($types as $index => $type) {
            $parts[] = "t{$index}: __type(name: ".json_encode($type).') { name fields(includeDeprecated: true) { name } inputFields { name } }';
        }

        return "query schemaCheck {\n  ".implode("\n  ", $parts)."\n}";
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $types
     * @return array<string, list<string>>
     */
    private function foundFields(array $data, array $types): array
    {
        $names = fn ($fields) => collect(is_array($fields) ? $fields : [])->pluck('name')->filter()->map(fn ($name) => (string) $name)->values()->all();

        $found = [
            'Query' => $names(data_get($data, '__schema.queryType.fields')),
            'Mutation' => $names(data_get($data, '__schema.mutationType.fields')),
        ];

        foreach ($types as $index => $type) {
            $node = $data["t{$index}"] ?? null;

            if (is_array($node)) {
                $found[$type] = array_values(array_unique([...$names($node['fields'] ?? null), ...$names($node['inputFields'] ?? null)]));
            }
        }

        return $found;
    }
}
