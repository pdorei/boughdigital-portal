<?php

namespace App\Services\Upwork\Client;

use App\Services\Upwork\UpworkOAuthService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Upwork's official GraphQL API (marketplaceJobPostingsSearch), authenticated
 * with the connected account's OAuth2 token. Read-only: it never submits
 * anything. A rate-limit response is surfaced immediately and never retried.
 *
 * Notes from the published schema: pagination_eq currently makes the
 * resolver fail, so only the default first page (newest first) is read; the
 * frequent schedule plus de-duplication covers the rest.
 */
class GraphqlUpworkClient implements UpworkClient
{
    /*
     * Field names follow Upwork's published GraphQL schema. Fields marked
     * UNVERIFIED have not yet been checked against a live response (no API key
     * at the time of writing): they appear in a community mirror of the schema
     * (appspringtechsas/upwork-api-markdown, October 2026) but not in a call we
     * have made. Every one is parsed null-safely, and a null payment status
     * sends the job to review, never to skip.
     *
     * TODO(upwork-api): once the key is approved, run one search and one
     * details call, confirm the UNVERIFIED fields return data, and remove the
     * markers (or the fields) accordingly.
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
        client {
          totalHires
          totalReviews
          totalSpent { rawValue currency }
          location { country }
          # UNVERIFIED: verificationStatus, totalPostedJobs, totalFeedback (see TODO above)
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
     * UNVERIFIED as a whole (see TODO above): marketplaceJobPosting(id),
     * contractorSelection.proposalRequirement.screeningQuestions and
     * clientCompanyPublic.paymentVerification come from the community schema
     * mirror. It is also unconfirmed whether "id" takes the search result's
     * id or its ciphertext; the search result's id is sent.
     */
    public const DETAILS_QUERY = <<<'GRAPHQL'
query jobDetails($id: ID!) {
  marketplaceJobPosting(id: $id) {
    id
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

    /** @var list<array{type: string, message: string, fields: list<string>}> */
    private array $warnings = [];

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

    public function __construct(private UpworkOAuthService $oauth) {}

    public function searchJobs(UpworkSearchQuery $query): array
    {
        // Only the keyword is sent: searches A/B/C are applied in code.
        $data = $this->post(self::SEARCH_QUERY, [
            'marketPlaceJobFilter' => ['searchExpression_eq' => $query->keyword],
            'searchType' => 'USER_JOBS_SEARCH',
            'sortAttributes' => [['field' => 'RECENCY']],
        ]);

        return collect(data_get($data, 'marketplaceJobPostingsSearch.edges', []))
            ->pluck('node')
            ->filter()
            ->map(fn (array $node) => UpworkJobData::fromNode($node))
            ->values()
            ->all();
    }

    public function jobDetails(string $postingId): ?UpworkJobDetails
    {
        $posting = data_get($this->post(self::DETAILS_QUERY, ['id' => $postingId]), 'marketplaceJobPosting');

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
        $data = $this->post('query currentUser { user { id name } }');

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
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public function post(string $query, array $variables = []): array
    {
        $token = $this->oauth->accessToken();

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout((int) config('upwork.timeout', 30))
                ->post(config('upwork.graphql_url'), ['query' => $query, 'variables' => $variables]);
        } catch (ConnectionException) {
            throw new UpworkApiException('Could not reach the Upwork API.');
        }

        $errors = array_values(array_filter((array) ($response->json('errors') ?? []), 'is_array'));
        $scopeErrors = array_values(array_filter($errors, fn (array $error) => $this->classify($error) === 'scope'));

        if ($response->status() === 429) {
            throw new UpworkRateLimitedException('Upwork rate limit reached (HTTP 429).');
        }

        if ($response->status() === 401) {
            throw new UpworkAuthenticationException('Upwork rejected the access token (HTTP 401). Reconnect Upwork.');
        }

        if ($response->status() === 403) {
            if ($scopeErrors !== []) {
                throw $this->scopeException($scopeErrors);
            }

            throw new UpworkAuthenticationException('Upwork refused access (HTTP 403). Reconnect Upwork.');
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
            throw new UpworkRateLimitedException('Upwork rate limit reached.');
        }

        if (in_array('auth', $types, true)) {
            $error = $errors[array_search('auth', $types, true)];

            throw new UpworkAuthenticationException('Upwork rejected the access token ('.(data_get($error, 'extensions.code') ?? 'auth error').'). Reconnect Upwork.');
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
