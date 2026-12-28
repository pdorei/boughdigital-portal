<?php

namespace App\Services\Upwork\Client;

use App\Services\Upwork\UpworkApiBudget;
use App\Services\Upwork\UpworkOAuthService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Upwork's official GraphQL API, authenticated with the connected account's
 * OAuth2 token. The queries here only read. The one mutation the application
 * may send (createJobProposal) lives in UpworkProposalSubmitter and goes
 * through post() like everything else.
 *
 * Every request counts towards the daily budget (UpworkApiBudget) before it
 * is sent. A rate-limit answer starts the cooldown and is never retried.
 *
 * Field names are cited from Upwork's GraphQL docs, saved outside the repo as
 * upwork-docs/upwork-graphql-docs.html ("docs:" line numbers below). The docs
 * describe the schema, not live answers: the schema-check lock
 * (UpworkSchemaCheck) confirms the same fields against the live API before
 * they are used.
 */
class GraphqlUpworkClient implements UpworkClient
{
    /*
     * docs: query marketplaceJobPostingsSearch :11324-11369 (arguments
     * marketPlaceJobFilter, searchType, sortAttributes; searchType is always
     * USER_JOBS_SEARCH :11332); filter searchExpression_eq :73453; sort field
     * RECENCY (MarketplaceJobPostingSearchSortField); connection edges :31824,
     * edge node :31879. Result fields (MarketplaceJobPostingSearchResult):
     * id :32102, ciphertext :32122, title :32112, description :32117,
     * publishedDateTime :32227, experienceLevel :32152, duration :32127,
     * amount :32142, hourlyBudgetMin :32257, hourlyBudgetMax :32262,
     * skills :32242 (name :32379, prettyName :32384), totalApplicants :32187,
     * applied :32217, client :32237. Money rawValue :73692, currency :73697.
     * Client (MarketplaceJobPostingSearchClientInfo): totalHires :31690,
     * totalPostedJobs :31695, totalSpent :31700, verificationStatus :31705,
     * location :31710 (country :32440), totalReviews :31715, totalFeedback :31720.
     *
     * Pages: pagination_eq (:73597) with after and first (:76890; "0" is the
     * start), pageInfo.endCursor and hasNextPage (:76841). A null connection
     * is an error, never "no jobs".
     */
    public const SEARCH_QUERY = <<<'GRAPHQL'
query searchJobs(
  $marketPlaceJobFilter: MarketplaceJobPostingsSearchFilter,
  $searchType: MarketplaceJobPostingSearchType,
  $sortAttributes: [MarketplaceJobPostingSearchSortAttribute]
) {
  marketplaceJobPostingsSearch(
    marketPlaceJobFilter: $marketPlaceJobFilter
    searchType: $searchType
    sortAttributes: $sortAttributes
  ) {
    totalCount
    pageInfo { endCursor hasNextPage }
    edges {
      node {
        id
        ciphertext
        title
        description
        publishedDateTime
        experienceLevel
        duration
        amount { rawValue currency }
        hourlyBudgetMin { rawValue currency }
        hourlyBudgetMax { rawValue currency }
        skills { name prettyName }
        totalApplicants
        applied
        client {
          totalHires
          totalReviews
          totalSpent { rawValue currency }
          location { country }
          verificationStatus
          totalPostedJobs
          totalFeedback
        }
      }
    }
  }
}
GRAPHQL;

    /**
     * docs: query marketplaceJobPosting(id: ID!) :4149-4182; the docs' own
     * example passes the search result's numeric id (:4138), which is what is
     * sent. MarketplaceJobPosting: contractTerms :31423, contractorSelection
     * :31428, clientCompanyPublic :31444. contractTerms.contractType :31291
     * (ContractType HOURLY | FIXED). contractorSelection.proposalRequirement
     * :31226 -> screeningQuestions :32941 -> question :33205, sequenceNumber
     * :33210. clientCompanyPublic.paymentVerification :33047 -> status :55347,
     * paymentVerified :55352.
     */
    public const DETAILS_QUERY = <<<'GRAPHQL'
query jobDetails($id: ID!) {
  marketplaceJobPosting(id: $id) {
    id
    contractTerms { contractType }
    contractorSelection {
      proposalRequirement {
        screeningQuestions { question sequenceNumber }
      }
    }
    clientCompanyPublic {
      paymentVerification { status paymentVerified }
    }
  }
}
GRAPHQL;

    /** docs: query user :16405-16421; CurrentUser.id :51068, name :51097. */
    public const CURRENT_USER_QUERY = 'query currentUser { user { id name } }';

    private const PAGE_SIZE = 50;

    /** @var list<array{type: string, message: string, fields: list<string>}> */
    private array $warnings = [];

    private ?string $cursor = null;

    /**
     * Error codes are matched exactly. Upwork's own code list is not public
     * at the time of writing, so these are the common GraphQL conventions;
     * unknown codes fall through to a plain API error, which never
     * disconnects the account.
     */
    private const AUTH_CODES = ['UNAUTHENTICATED', 'UNAUTHORIZED', 'INVALID_TOKEN', 'TOKEN_EXPIRED', 'EXPIRED_TOKEN'];

    private const RATE_LIMIT_CODES = ['RATE_LIMITED', 'TOO_MANY_REQUESTS', 'THROTTLED'];

    private const SCOPE_CODES = ['INSUFFICIENT_SCOPE', 'MISSING_SCOPE', 'FORBIDDEN'];

    /**
     * Upwork's documented missing-scope message reads "The client or
     * authentication token doesn't have enough oauth2 permissions/scopes to
     * access: [fields]".
     */
    private const SCOPE_MESSAGE = '/oauth2 permissions\s*\/\s*scopes/i';

    public function __construct(
        private UpworkOAuthService $oauth,
        private UpworkApiBudget $budget,
    ) {}

    public function searchJobs(UpworkSearchQuery $query): array
    {
        $this->cursor = null;
        // Keywords plus the filters Upwork applies itself (UpworkSearchQuery,
        // UpworkSearchFilters::serverFilters); the rest is filtered in code.
        $data = $this->post(self::SEARCH_QUERY, [
            'marketPlaceJobFilter' => [...$query->filter(), 'pagination_eq' => ['after' => $query->after ?? '0', 'first' => self::PAGE_SIZE]],
            'searchType' => 'USER_JOBS_SEARCH',
            'sortAttributes' => [['field' => 'RECENCY']],
        ], 'search');

        $found = $data['marketplaceJobPostingsSearch'] ?? null;
        if (! is_array($found) || (! is_array($found['edges'] ?? null) && (int) ($found['totalCount'] ?? 1) !== 0)) {
            throw new UpworkApiException('Upwork answered without search results, so it is not known whether there are new jobs. Try again later.');
        }

        $next = data_get($found, 'pageInfo.endCursor');
        $this->cursor = data_get($found, 'pageInfo.hasNextPage') === true && filled($next) && (string) $next !== $query->after ? (string) $next : null;

        // A node without any id cannot be stored or de-duplicated: it is dropped.
        return collect($found['edges'] ?? [])
            ->pluck('node')
            ->filter(fn ($node) => is_array($node))
            ->map(fn (array $node) => UpworkJobData::fromNode($node))
            ->filter()
            ->values()
            ->all();
    }

    public function nextCursor(): ?string
    {
        return $this->cursor;
    }

    public function jobDetails(string $postingId): ?UpworkJobDetails
    {
        $posting = data_get($this->post(self::DETAILS_QUERY, ['id' => $postingId], 'details'), 'marketplaceJobPosting');

        if (! is_array($posting)) {
            return null;
        }

        $questions = collect(data_get($posting, 'contractorSelection.proposalRequirement.screeningQuestions') ?? [])
            ->filter(fn ($item) => is_array($item) && filled($item['question'] ?? null))
            ->sortBy(fn (array $item) => $item['sequenceNumber'] ?? PHP_INT_MAX)
            ->pluck('question')
            ->map(fn ($question) => trim((string) $question))
            ->values()
            ->all();

        $verification = data_get($posting, 'clientCompanyPublic.paymentVerification');
        $verified = is_array($verification)
            ? (is_bool($verification['paymentVerified'] ?? null) ? $verification['paymentVerified'] : UpworkJobData::paymentVerified($verification['status'] ?? null))
            : null;

        return new UpworkJobDetails(
            screeningQuestions: $questions ?: null,
            clientPaymentVerified: $verified,
            jobType: UpworkJobData::contractType(data_get($posting, 'contractTerms.contractType')),
            raw: $posting,
        );
    }

    /**
     * One small read-only call that proves the token works: the connected
     * user's id and name.
     *
     * @return array{id: ?string, name: ?string}
     */
    public function currentUser(): array
    {
        $data = $this->post(self::CURRENT_USER_QUERY, [], 'connection_test');

        return ['id' => data_get($data, 'user.id'), 'name' => data_get($data, 'user.name')];
    }

    /**
     * Errors Upwork returned alongside usable data since the last call to
     * this method. The data was kept; callers record these so a partial
     * answer is never mistaken for a clean one.
     *
     * @return list<array{type: string, message: string, fields: list<string>}>
     */
    public function pullWarnings(): array
    {
        [$warnings, $this->warnings] = [$this->warnings, []];

        return $warnings;
    }

    /**
     * Sends one GraphQL request and classifies failures:
     *
     * - HTTP 429, or a rate-limit error code             -> UpworkRateLimitedException
     * - HTTP 401, or an authentication error code        -> UpworkAuthenticationException (needs reconnecting)
     * - Upwork's "not enough oauth2 permissions/scopes"  -> UpworkScopeException (names the fields; the connection stays)
     * - HTTP 403 without that message                    -> UpworkAuthenticationException
     * - anything else                                    -> UpworkApiException
     *
     * Errors are classified by status code, error code and Upwork's documented
     * scope message, never by loose words such as "token" or "scope" (a syntax
     * error like "Unexpected token" is an API error, not an auth failure).
     * When the response carries data as well as errors, the data is returned,
     * the errors are logged and kept as warnings (see pullWarnings()).
     *
     * $kind is the budget category (see UpworkApiBudget::KINDS). $headers
     * adds request headers, e.g. X-Upwork-API-TenantId for Apply.
     *
     * @param  array<string, mixed>  $variables
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     *
     * @throws UpworkBudgetExceededException before sending, when the budget is used up
     */
    public function post(string $query, array $variables, string $kind, array $headers = []): array
    {
        $token = $this->oauth->accessToken();
        $this->budget->reserve($kind);

        try {
            $response = Http::withToken($token)
                ->withHeaders($headers)
                ->acceptJson()
                ->timeout((int) config('upwork.timeout', 30))
                ->post(config('upwork.graphql_url'), ['query' => $query, 'variables' => $variables === [] ? new \stdClass : $variables]);
        } catch (ConnectionException $exception) {
            throw new UpworkApiException('Could not reach the Upwork API. The connection is kept. Check the internet connection and try again in a few minutes.', previous: $exception);
        }

        $errors = array_values(array_filter((array) ($response->json('errors') ?? []), 'is_array'));
        $scopeErrors = array_values(array_filter($errors, fn (array $error) => $this->classify($error) === 'scope'));

        if ($response->status() === 429) {
            $this->budget->cooldown();

            throw new UpworkRateLimitedException('Upwork rate limit reached (HTTP 429).');
        }

        if ($response->status() === 401) {
            throw new UpworkAuthenticationException('Upwork rejected the access token (HTTP 401): it has expired, or access was withdrawn at Upwork. Reconnect Upwork.');
        }

        if ($response->status() === 403) {
            if ($scopeErrors !== []) {
                throw $this->scopeException($scopeErrors);
            }

            throw new UpworkForbiddenException('Upwork refused permission (HTTP 403). Check the permissions of the key in the Upwork API Center, then reconnect Upwork.');
        }

        if ($response->failed()) {
            throw new UpworkApiException("Upwork API error (HTTP {$response->status()}).");
        }

        $data = $response->json('data');

        if ($errors === []) {
            return (array) ($data ?? []);
        }

        foreach ($errors as $error) {
            Log::warning('upwork.graphql_error', [
                'type' => $this->classify($error),
                'code' => data_get($error, 'extensions.code'),
                'path' => $this->path($error),
                'message' => Str::limit((string) ($error['message'] ?? ''), 300),
            ]);
        }

        $types = array_map(fn (array $error) => $this->classify($error), $errors);

        if (in_array('rate_limit', $types, true)) {
            $this->budget->cooldown();

            throw new UpworkRateLimitedException('Upwork rate limit reached.');
        }

        if (in_array('auth', $types, true)) {
            $error = $errors[array_search('auth', $types, true)];

            $message = 'Upwork rejected the access token ('.(data_get($error, 'extensions.code') ?? 'auth error').'). Reconnect Upwork.';

            throw strtoupper((string) data_get($error, 'extensions.code')) === 'UNAUTHORIZED' ? new UpworkForbiddenException($message) : new UpworkAuthenticationException($message);
        }

        if (! is_array($data) || array_filter($data, fn ($value) => $value !== null) === []) {
            if ($scopeErrors !== []) {
                throw $this->scopeException($scopeErrors);
            }

            throw new UpworkApiException('Upwork API error: '.Str::limit((string) ($errors[0]['message'] ?? 'Unknown GraphQL error'), 200));
        }

        foreach ($errors as $error) {
            $isScope = $this->classify($error) === 'scope';
            $fields = $isScope ? $this->scopeFields([$error]) : array_filter([$this->path($error)]);

            $this->warnings[] = [
                'type' => $isScope ? 'missing_scope' : 'graphql_error',
                'message' => $isScope
                    ? 'Missing Upwork API scope for: '.(implode(', ', $fields) ?: 'unknown field').'. Those fields came back empty.'
                    : 'Upwork returned an error with partial data: '.Str::limit((string) ($error['message'] ?? ''), 200),
                'fields' => array_values($fields),
            ];
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $error
     * @return 'auth'|'rate_limit'|'scope'|'other'
     */
    private function classify(array $error): string
    {
        $code = strtoupper((string) data_get($error, 'extensions.code', ''));

        return match (true) {
            in_array($code, self::RATE_LIMIT_CODES, true) => 'rate_limit',
            in_array($code, self::AUTH_CODES, true) => 'auth',
            in_array($code, self::SCOPE_CODES, true), (bool) preg_match(self::SCOPE_MESSAGE, (string) ($error['message'] ?? '')) => 'scope',
            default => 'other',
        };
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     */
    private function scopeException(array $errors): UpworkScopeException
    {
        $fields = $this->scopeFields($errors);

        return new UpworkScopeException(
            'The Upwork API key is missing a scope for: '.(implode(', ', $fields) ?: 'the requested fields')
                .'. Add the scope to the key in Upwork\'s developer portal, then reconnect Upwork.',
            $fields,
        );
    }

    /**
     * Fields named in the error message ("... to access: [a, b]") plus each error's path.
     *
     * @param  list<array<string, mixed>>  $errors
     * @return list<string>
     */
    private function scopeFields(array $errors): array
    {
        $fields = [];

        foreach ($errors as $error) {
            if (preg_match('/access:?\s*\[?([^\]]+)\]?\s*$/i', (string) ($error['message'] ?? ''), $match)) {
                array_push($fields, ...array_map('trim', explode(',', $match[1])));
            }

            if ($path = $this->path($error)) {
                $fields[] = $path;
            }
        }

        return array_values(array_unique(array_filter(array_map(fn ($field) => Str::limit(trim((string) $field, " .'\""), 120), $fields))));
    }

    /**
     * @param  array<string, mixed>  $error
     */
    private function path(array $error): ?string
    {
        $path = $error['path'] ?? null;

        return is_array($path) && $path !== [] ? implode('.', array_map('strval', $path)) : null;
    }
}
