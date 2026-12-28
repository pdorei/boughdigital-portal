<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkActivityClient;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkBudgetExceededException;
use App\Services\Upwork\Client\UpworkForbiddenException;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use App\Services\Upwork\Client\UpworkScopeException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * The schema-check lock. Before discovery or Apply use the API, the live
 * schema is checked for every type and field the code sends or reads; a
 * missing field locks that feature, with the reason shown on Connections,
 * instead of guessing.
 *
 * Upwork refuses a request that repeats "fields" or "inputFields" ("not asking
 * for introspection in good faith"), so every type is one small request with
 * one of the two lists. Each counts as "schema_check", with a short pause in
 * between. Every answer is saved at once and kept for schema_check_ttl_hours
 * (24): a check that was stopped goes on where it was, and a type that two
 * groups use is asked once.
 *
 * Each group has its own result:
 * - passed: every field is there.
 * - missing: Upwork answered, and a field is not there.
 * - unchecked: Upwork did not answer for a type. This says nothing about the
 *   fields, so the group stays locked and the next check tries again.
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

    /** Input types list "inputFields", every other type "fields" (docs: "definition-input-object"). */
    private const INPUT_TYPES = [
        'MarketplaceJobPostingsSearchFilter', 'Pagination', 'SearchTerm',
        'CreateJobProposalInput', 'CreateProposalSelectedContractor', 'CreateProposalQuestion',
        'RoomFilter', 'RoomStoryFilter', 'StoryFilter', 'VendorProposalFilter', 'VendorProposalSortAttribute',
    ];

    /** Seconds after which no new request starts: somebody waits for a page, or a queue job works. */
    public const PAGE_SECONDS = 20;

    public const JOB_SECONDS = 120;

    /** An answer this close to its end is asked again, so a new result does not end minutes later. */
    private const RENEW_MINUTES = 60;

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
     * Why $group is locked, or null when it may be used. Asks Upwork only for
     * what is not known yet: a group that passed or misses a field keeps that
     * result until the TTL ends.
     *
     * @throws UpworkRateLimitedException|UpworkAuthenticationException|UpworkBudgetExceededException when the check itself cannot be made
     */
    public function lockReason(string $group, int $seconds = self::PAGE_SECONDS): ?string
    {
        if (UpworkDriver::usesFixtures()) {
            return null;
        }

        if ($this->needsCheck($group)) {
            $this->check([$group], $seconds);
        }

        return $this->storedLockReason($group);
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

        $record = $this->fresh()['groups'][$group] ?? null;

        return $record === null
            ? 'The Upwork schema has not been checked in the last '.$this->ttl().' hours. Press Check schema on Connections.'
            : $this->reason($record, $group);
    }

    /** Whether nothing is known about $group: not checked, expired, or Upwork did not answer for all of it. */
    public function needsCheck(string $group): bool
    {
        $record = $this->fresh()['groups'][$group] ?? null;

        return $record === null || self::state($record) === 'unchecked';
    }

    /**
     * Checks $names (every group when null) and stores the result. A group
     * that passed is left alone until its TTL ends, and confirmed types are
     * not asked again. The first type of a group without an answer ends that
     * group, not the others.
     *
     * Rate limits, a refused sign-in and a used-up budget are stored as
     * "unchecked" and rethrown (they say nothing about the schema).
     *
     * @param  list<string>|null  $names
     * @return array<string, mixed>
     */
    public function check(?array $names = null, int $seconds = self::PAGE_SECONDS): array
    {
        $groups = self::groups();
        $stored = $this->fresh();
        $due = array_values(array_filter($names ?? array_keys($groups), fn (string $name) => ! ($stored['groups'][$name]['ok'] ?? false)));

        // First of all, so a check that is cut off never leaves an older result standing.
        $this->store($due, [], 'The check was not finished.');

        $asked = $failed = [];
        $stopped = $thrown = null;
        $end = hrtime(true) + $seconds * 1_000_000_000;

        foreach ($due as $name) {
            foreach ($groups[$name] as $type => $fields) {
                if (isset($failed[$type])) {
                    continue 2;
                }
                if (isset($asked[$type]) || $this->isConfirmed($type, $fields)) {
                    continue;
                }
                if ($asked !== []) {
                    if (hrtime(true) >= $end) {
                        $stopped = 'The check takes more than one step.';
                        break 2;
                    }
                    Sleep::for((int) config('upwork.schema_check.pause_ms', 300))->milliseconds();
                }

                $asked[$type] = true;

                try {
                    $this->integrations->putUpworkSetting("schema_check.types.$type", $this->ask($type));
                } catch (UpworkApiException $exception) {
                    $failed[$type] = ['problem' => Str::limit($exception->getMessage(), 250), 'next_step' => $this->nextStep($exception)];
                    $refused = $exception instanceof UpworkAuthenticationException && ! $exception instanceof UpworkForbiddenException;

                    if ($refused || $exception instanceof UpworkRateLimitedException || $exception instanceof UpworkBudgetExceededException) {
                        $thrown = $exception;
                    }
                    // Without a connection every other type would wait for the same timeout.
                    if ($thrown || $exception->getPrevious() instanceof ConnectionException) {
                        $stopped = 'The check stopped before this part: '.$failed[$type]['problem'];
                        break 2;
                    }

                    continue 2;
                }
            }
        }

        $this->store($due, $failed, $stopped);
        $this->showProblem();

        if ($thrown) {
            throw $thrown;
        }

        return $this->fresh() ?? ['checked_at' => null, 'error' => null, 'groups' => []];
    }

    /**
     * The stored result with only the groups that still count, or null when
     * none does.
     *
     * @return array<string, mixed>|null
     */
    public function fresh(): ?array
    {
        $stored = $this->stored();
        // Before each type had its own request, one error stood for all groups. It says nothing about any of them.
        $oldError = filled($stored['error'] ?? null);

        $groups = array_filter($stored['groups'] ?? [], fn (array $record) => $this->isRecent($record['checked_at'] ?? $stored['checked_at'] ?? null)
            && ! ($oldError && ! ($record['ok'] ?? false)));

        return $groups === [] ? null : [...$stored, 'groups' => $groups];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return 'passed'|'missing'|'unchecked'
     */
    public static function state(array $record): string
    {
        return match (true) {
            (bool) ($record['ok'] ?? false) => 'passed',
            isset($record['state']) => $record['state'],
            default => ($record['missing'] ?? []) === [] ? 'unchecked' : 'missing',
        };
    }

    /**
     * One request for one type, with one list.
     *
     * @return array{at: string, exists: bool, asked: list<string>, found: list<string>}
     *
     * @throws UpworkApiException when the answer is missing or not complete
     */
    private function ask(string $type): array
    {
        $list = in_array($type, self::INPUT_TYPES, true) ? 'inputFields' : 'fields';
        $selection = $list === 'fields' ? 'fields(includeDeprecated: true)' : 'inputFields';

        $data = $this->client->post('query schemaCheck($name: String!) { __type(name: $name) { name '.$selection.' { name } } }', ['name' => $type], 'schema_check');

        if ($warnings = $this->client->pullWarnings()) {
            throw new UpworkApiException('Upwork gave only part of the answer. '.$warnings[0]['message']);
        }
        if (! array_key_exists('__type', $data)) {
            throw new UpworkApiException('Upwork answered without the type.');
        }

        $node = $data['__type'];
        $names = array_filter(array_column(is_array($node[$list] ?? null) ? $node[$list] : [], 'name'), 'is_string');
        if ($node !== null && $names === []) {
            throw new UpworkApiException('Upwork answered without the list of fields.');
        }

        // Only our own fields are kept, not the schema of Upwork.
        $asked = collect(self::groups())->flatMap(fn (array $group) => $group[$type] ?? [])->unique()->values()->all();

        return ['at' => now()->toISOString(), 'exists' => $node !== null, 'asked' => $asked, 'found' => array_values(array_intersect($asked, $names))];
    }

    /** @param  list<string>  $fields */
    private function isConfirmed(string $type, array $fields): bool
    {
        $answer = $this->stored()['types'][$type] ?? null;

        return is_array($answer) && $this->isRecent($answer['at'] ?? null, self::RENEW_MINUTES) && array_diff($fields, $answer['found'] ?? []) === [];
    }

    /**
     * Writes the result of the groups in $due, and of any other group whose
     * types are all known. Other results stay as they are.
     *
     * @param  list<string>  $due
     * @param  array<string, array{problem: string, next_step: string}>  $failed
     */
    private function store(array $due, array $failed, ?string $stopped): void
    {
        $stored = $this->stored();
        $records = $this->fresh()['groups'] ?? [];

        foreach (self::groups() as $name => $expected) {
            $record = $this->evaluate($expected, $stored['types'] ?? [], $failed, $stopped);

            if (in_array($name, $due, true) || $record['state'] !== 'unchecked') {
                $records[$name] = $record;
            }
        }

        $this->integrations->putUpworkSetting('schema_check', ['checked_at' => now()->toISOString(), 'error' => null, 'groups' => $records, 'types' => $stored['types'] ?? []]);
    }

    /**
     * @param  array<string, list<string>>  $expected
     * @param  array<string, array<string, mixed>>  $answers
     * @param  array<string, array{problem: string, next_step: string}>  $failed
     * @return array<string, mixed>
     */
    private function evaluate(array $expected, array $answers, array $failed, ?string $stopped): array
    {
        $missing = $open = $times = [];

        foreach ($expected as $type => $fields) {
            $answer = $answers[$type] ?? null;

            if (isset($failed[$type]) || ! is_array($answer) || ! $this->isRecent($answer['at'] ?? null) || array_diff($fields, $answer['asked'] ?? []) !== []) {
                $open[] = $type;

                continue;
            }

            $times[] = $answer['at'];
            array_push($missing, ...($answer['exists'] ? array_map(fn (string $field) => "$type.$field", array_values(array_diff($fields, $answer['found']))) : ["$type (the whole type)"]));
        }

        $record = ['ok' => $open === [] && $missing === [], 'missing' => $missing, 'checked' => count($times), 'total' => count($expected), 'failed_type' => null, 'problem' => null, 'next_step' => null];

        if ($open === []) {
            // As old as its oldest answer, so no answer is used for longer than the TTL.
            return [...$record, 'state' => $missing === [] ? 'passed' : 'missing', 'checked_at' => min($times),
                'next_step' => $missing === [] ? null : 'Upwork changed these fields. Ask the developer to update the portal, then press Check schema.'];
        }

        $type = array_values(array_intersect($open, array_keys($failed)))[0] ?? null;

        return [...$record, 'state' => 'unchecked', 'checked_at' => now()->toISOString(), 'failed_type' => $type,
            'problem' => $failed[$type]['problem'] ?? $stopped ?? 'The check was not finished.',
            'next_step' => $failed[$type]['next_step'] ?? 'Press Check schema to go on. Confirmed types are kept.'];
    }

    private function nextStep(UpworkApiException $exception): string
    {
        return match (true) {
            $exception instanceof UpworkRateLimitedException => 'Wait until the limit ends, then press Check schema. Confirmed types are kept.',
            $exception instanceof UpworkBudgetExceededException => 'Press Check schema tomorrow. Confirmed types are kept.',
            $exception instanceof UpworkForbiddenException, $exception instanceof UpworkScopeException => 'Check the permissions of the key in the Upwork API Center, connect Upwork again, then press Check schema.',
            $exception instanceof UpworkAuthenticationException => 'Connect Upwork again, then press Check schema.',
            $exception->getPrevious() instanceof ConnectionException => 'Press Check schema again in a few minutes. Confirmed types are kept.',
            default => 'Press Check schema again. If the same type fails again, send this message to the developer.',
        };
    }

    /** The connection shows why searching or sending is locked, and stops showing it once that is solved. */
    private function showProblem(): void
    {
        $locked = collect($this->fresh()['groups'] ?? [])->only(['discovery', 'apply'])
            ->map(fn (array $record, string $name) => $this->reason($record, $name))->filter();

        $locked->isEmpty()
            ? $this->integrations->clearProblem(PlatformIntegrationProvider::Upwork, ['Schema check: ', 'Discovery is locked: ', 'Apply is locked: '])
            : $this->integrations->recordProblem(PlatformIntegrationProvider::Upwork, 'Schema check: '.$locked->implode(' '));
    }

    /** @param  array<string, mixed>  $record */
    private function reason(array $record, string $group): ?string
    {
        $state = self::state($record);

        if ($state === 'passed') {
            return null;
        }

        $locked = Str::ucfirst($group).' is locked: ';

        if ($state === 'unchecked') {
            return $locked.'the schema could not be checked'.(filled($record['failed_type'] ?? null) ? " (type {$record['failed_type']})" : '').'. '
                .trim(($record['problem'] ?? '').' '.($record['next_step'] ?? 'Press Check schema on Connections.'));
        }

        $missing = $record['missing'];

        return $locked.'the live Upwork schema is missing '.implode(', ', array_slice($missing, 0, 8))
            .(count($missing) > 8 ? ' and '.(count($missing) - 8).' more' : '').'.'.(filled($record['next_step'] ?? null) ? ' '.$record['next_step'] : '');
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        $stored = $this->integrations->get(PlatformIntegrationProvider::Upwork)->setting('schema_check');

        return is_array($stored) ? $stored : [];
    }

    private function isRecent(?string $time, int $marginMinutes = 0): bool
    {
        return $time !== null && CarbonImmutable::parse($time)->gt(now()->subHours($this->ttl())->addMinutes($marginMinutes));
    }

    private function ttl(): int
    {
        return (int) config('upwork.schema_check_ttl_hours', 24);
    }
}
