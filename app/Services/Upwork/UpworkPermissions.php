<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Models\PlatformIntegration;
use App\Models\User;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkForbiddenException;
use App\Services\Upwork\Client\UpworkScopeException;
use Carbon\CarbonImmutable;

/**
 * Which permissions the Upwork API key needs, and which it has. They are chosen on the key at Upwork, and Upwork has no
 * call that lists them. So the portal asks one small question for each permission it needs now and remembers the
 * answer. The questions return a name and two numbers: no job is read or stored. "Submit Proposal" cannot be asked
 * without sending something, and the locked reads have their own check (UpworkCapabilities).
 */
class UpworkPermissions
{
    public const GRANTED = 'granted';

    public const MISSING = 'missing';

    public const UNKNOWN = 'unknown';

    /** Name => [permission as Upwork calls it, what it is for, when it is needed]. */
    public const NEEDED = [
        'common' => ['Common Entities - Read-Only Access', 'Connect and test the connection', 'now'],
        'search' => ['Read marketplace Job Postings', 'Search for jobs and read their details', 'now'],
        'connects' => ['Ad Credits and Connects Information - Read-Only Access', 'Show the Connects balance before a proposal is sent', 'optional'],
        'submit' => ['Submit Proposal', 'Send a proposal from the portal', 'later'],
    ];

    /** docs: marketplaceJobPostingsSearch :11324, totalCount :31810, pagination_eq :73597; connectsSummary :8648, connectsBalance :40467. */
    private const QUESTIONS = [
        'common' => ['discovery', GraphqlUpworkClient::CURRENT_USER_QUERY, 'user.id'],
        'search' => ['discovery', 'query permissionSearch { marketplaceJobPostingsSearch(marketPlaceJobFilter: {searchExpression_eq: "seo", pagination_eq: {after: "0", first: 1}}, searchType: USER_JOBS_SEARCH) { totalCount } }', 'marketplaceJobPostingsSearch.totalCount'],
        'connects' => ['connects', UpworkConnects::QUERY, 'connectsSummary.connectsBalance'],
    ];

    public function __construct(private PlatformIntegrationService $integrations, private GraphqlUpworkClient $client, private UpworkSchemaCheck $schema) {}

    /** @return list<array{name: string, permission: string, use: string, when: string, state: string, note: ?string}> */
    public function list(): array
    {
        $integration = $this->integrations->get(PlatformIntegrationProvider::Upwork);
        $rows = [];
        foreach (self::NEEDED as $name => [$permission, $use, $when]) {
            $answer = $this->isCurrent($integration, $integration->setting('permissions.checked_at')) ? $integration->setting("permissions.answers.$name") : null;
            $rows[] = [
                'name' => $name, 'permission' => $permission, 'use' => $use, 'when' => $when, 'state' => $answer['state'] ?? self::UNKNOWN,
                'note' => $name === 'submit' ? 'It cannot be checked without sending a proposal. Look at the key in the Upwork API Center.' : ($answer['note'] ?? null),
            ];
        }
        foreach (UpworkCapabilities::READS as $name => [$use, , $permission]) {
            $known = $this->isCurrent($integration, $integration->setting("reads.$name.access_checked_at"));
            $rows[] = [
                'name' => $name, 'permission' => $permission, 'use' => $use, 'when' => 'later',
                'state' => $known ? ($integration->setting("reads.$name.access") ? self::GRANTED : self::MISSING) : self::UNKNOWN,
                'note' => $known ? null : 'This read is locked. It has its own access check on the Upwork overview.',
            ];
        }

        return $rows;
    }

    public function isMissing(string $name): bool
    {
        return collect($this->list())->contains(fn (array $row) => $row['name'] === $name && $row['state'] === self::MISSING);
    }

    /**
     * Asks Upwork now: three small calls, and first the schema check of these groups when it was not made today.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(User $user): array
    {
        if ($reason = $this->cannotCheck()) {
            return ['ok' => false, 'message' => $reason];
        }
        $answers = [];
        try {
            $open = array_values(array_filter(array_unique(array_column(self::QUESTIONS, 0)), $this->schema->needsCheck(...)));
            $schema = $open === [] ? $this->schema->fresh() : $this->schema->check($open);
            foreach (self::QUESTIONS as $name => [$group, $query, $field]) {
                $answers[$name] = ($schema['groups'][$group]['ok'] ?? false)
                    ? $this->ask($query, $field, $name === 'common')
                    : ['state' => self::UNKNOWN, 'note' => 'Not asked: the schema check did not confirm these fields. Press Check schema.'];
            }
        } catch (UpworkApiException $exception) {
            // No answer about the permissions: a lost connection, a limit or a refused sign-in. Earlier answers stay.
            if ($exception instanceof UpworkAuthenticationException && ! $exception instanceof UpworkForbiddenException) {
                $this->integrations->markError(PlatformIntegrationProvider::Upwork, $exception->getMessage());
            }

            return $this->finish($user, false, 'The permissions could not be checked. '.$exception->getMessage());
        }
        $this->integrations->putUpworkSetting('permissions', ['checked_at' => now()->toISOString(), 'answers' => $answers]);

        $names = fn (string $state, array $when) => collect($answers)->filter(fn (array $answer, string $name) => $answer['state'] === $state && in_array(self::NEEDED[$name][2], $when, true))->keys()->map(fn (string $name) => '"'.self::NEEDED[$name][0].'"')->implode(', ');
        if ($missing = $names(self::MISSING, ['now'])) {
            return $this->finish($user, false, "Missing on the Upwork key: $missing. Add it in the Upwork API Center, then connect Upwork again.");
        }
        if ($unknown = $names(self::UNKNOWN, ['now'])) {
            return $this->finish($user, false, "Upwork gave no clear answer about: $unknown. See the list of permissions.");
        }
        $optional = $names(self::MISSING, ['optional']);

        return $this->finish($user, true, 'The Upwork key has every permission that is needed now.'.($optional ? " Optional and not granted: $optional." : ''));
    }

    private function cannotCheck(): ?string
    {
        return match (true) {
            UpworkDriver::problem() !== null => UpworkDriver::problem(),
            UpworkDriver::usesFixtures() => 'The portal uses test data, so there is no Upwork key to check.',
            ! $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected() => 'Connect Upwork first.',
            default => null,
        };
    }

    /** @return array{state: string, note: ?string} */
    private function ask(string $query, string $field, bool $first): array
    {
        try {
            $data = $this->client->post($query, [], 'permission_check');
        } catch (UpworkScopeException|UpworkForbiddenException) {
            return ['state' => self::MISSING, 'note' => null];
        } catch (UpworkApiException $exception) {
            // Upwork answered the first question, so this error belongs to this question alone.
            if ($first || $exception::class !== UpworkApiException::class) {
                throw $exception;
            }

            return ['state' => self::UNKNOWN, 'note' => $exception->getMessage()];
        }
        $warnings = $this->client->pullWarnings();
        if (data_get($data, $field) !== null) {
            return ['state' => self::GRANTED, 'note' => null];
        }

        return in_array('missing_scope', array_column($warnings, 'type'), true)
            ? ['state' => self::MISSING, 'note' => null]
            : ['state' => self::UNKNOWN, 'note' => 'Upwork answered without the expected value.'];
    }

    /** A new connection can have other permissions, so an older answer does not count. */
    private function isCurrent(PlatformIntegration $integration, ?string $checkedAt): bool
    {
        return $checkedAt !== null && $integration->isConnected() && ! ($integration->connected_at && CarbonImmutable::parse($checkedAt)->lt($integration->connected_at->startOfSecond()));
    }

    /** @return array{ok: bool, message: string} */
    private function finish(User $user, bool $ok, string $message): array
    {
        $this->integrations->logTest(PlatformIntegrationProvider::Upwork, $user, $ok, $message);

        return ['ok' => $ok, 'message' => $message];
    }
}
