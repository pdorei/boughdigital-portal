<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Retention\ProviderRetention;
use App\Services\Upwork\Client\UpworkApiException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * What the Upwork connection may do now, and why not. Reading messages,
 * outcomes and contracts needs all of: the server setting
 * (config/upwork.php, off by default), a connection, a passed schema check
 * and an access check Upwork answered. None of these can be set from the
 * browser alone, and nothing here sends anything.
 */
class UpworkCapabilities
{
    /** Capability => [label, server setting, Upwork permission, minutes between reads]. */
    public const READS = [
        'messages' => ['Read message rooms', 'UPWORK_READ_MESSAGES', 'Messaging - Read-Only Access', 60],
        'outcomes' => ['Read results of sent proposals', 'UPWORK_READ_OUTCOMES', 'Client Proposals - Read And Write Access', 360],
        'contracts' => ['Read contract status', 'UPWORK_READ_CONTRACTS', 'Offer - Read-Only Access', 360],
    ];

    public function __construct(
        private PlatformIntegrationService $integrations,
        private UpworkSchemaCheck $schema,
        private UpworkApiBudget $budget,
        private UpworkSettingsService $settings,
    ) {}

    /** The reads the server setting allows. Only these are part of the schema check. */
    public static function allowed(): array
    {
        return array_values(array_filter(array_keys(self::READS), fn (string $name) => (bool) config("upwork.reads.$name", false)));
    }

    /** Why a read is off, or null when it may run. $access false skips the access check, for making that check. */
    public function lockReason(string $name, bool $access = true): ?string
    {
        [, $setting, $permission] = self::READS[$name];
        if (! config("upwork.reads.$name", false)) {
            return "Switched off on the server. After Upwork approves the permission \"$permission\" for the API key, set $setting=true.";
        }
        if (UpworkDriver::usesFixtures()) {
            return 'The portal uses test data, so nothing is read from Upwork.';
        }
        if ($reason = ProviderRetention::blocked(ProviderRetention::UPWORK)) {
            return $reason;
        }
        $integration = $this->integrations->get(PlatformIntegrationProvider::Upwork);
        if (! $integration->isConnected()) {
            return 'Upwork is not connected. Open Connections and connect it.';
        }
        $check = $this->schema->fresh();
        if ($check === null || ! isset($check['groups'][$name])) {
            return 'Open Connections and run the schema check first.';
        }
        if ($reason = $this->schema->storedLockReason($name)) {
            return $reason;
        }
        if (! $access) {
            return null;
        }
        $checked = $integration->setting("reads.$name.access_checked_at");
        // A new connection can have other permissions, so an older check does not count.
        if (! $checked || ($integration->connected_at && CarbonImmutable::parse($checked)->lt($integration->connected_at))) {
            return 'Press Check access to see if Upwork allows this.';
        }

        return $integration->setting("reads.$name.access") ? null : "Upwork did not allow this. Add the permission \"$permission\" to the API key, connect again and press Check access.";
    }

    /** The schema check counts for a day. Before a scheduled read it is made again, once an hour at most and only when a read is allowed. */
    public function renewCheck(): void
    {
        $integration = $this->integrations->get(PlatformIntegrationProvider::Upwork);
        if (self::allowed() === [] || UpworkDriver::usesFixtures() || ! $integration->isConnected() || $this->budget->coolingDownUntil()) {
            return;
        }
        $open = array_values(array_filter(self::allowed(), $this->schema->needsCheck(...)));
        if ($open === []) {
            return;
        }
        if (Cache::add('upwork:renew-schema-check', true, now()->addHour())) {
            try {
                $this->schema->check($open, UpworkSchemaCheck::JOB_SECONDS);
            } catch (UpworkApiException) {
                // The reads stay locked and say that the check is missing.
            }
        }
    }

    public function isDue(string $name): bool
    {
        if ($this->lockReason($name) !== null || $this->budget->coolingDownUntil()) {
            return false;
        }
        $last = $this->integrations->get(PlatformIntegrationProvider::Upwork)->setting("reads.$name.last_run_at");

        return ! $last || CarbonImmutable::parse($last)->lte(now()->subMinutes(self::READS[$name][3])->addSeconds(30));
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $integration = $this->integrations->get(PlatformIntegrationProvider::Upwork);
        $connected = $integration->isConnected();
        $usage = $this->budget->usage();
        $check = $this->schema->fresh();
        $base = UpworkDriver::usesFixtures() ? null : (! $connected ? 'Upwork is not connected. Open Connections and connect it.' : ProviderRetention::blocked(ProviderRetention::UPWORK));
        $settings = $this->settings->settings();
        // Searching and sending count when they were not checked at all; the others only with a result.
        $states = collect(['discovery' => [], 'apply' => [], ...($check['groups'] ?? [])])->map(UpworkSchemaCheck::state(...));
        $fixed = [
            ['name' => 'search', 'label' => 'Search for jobs', // A search makes a missing check itself, so only a failed one closes it.
                'reason' => $base ?? (isset($check['groups']['discovery']) ? $this->schema->storedLockReason('discovery') : null)],
            ['name' => 'apply', 'label' => 'Send a proposal a person confirmed', 'reason' => ($settings['apply']['enabled'] ?? false) ? ($connected || UpworkDriver::usesFixtures() ? null : $base) ?? $this->schema->storedLockReason('apply') : 'Switched off in Search settings.'],
            ['name' => 'automatic', 'label' => 'Check for jobs automatically', 'reason' => match (true) {
                ! config('upwork.automatic_checking', false) => 'Switched off on the server. Set UPWORK_AUTOMATIC_CHECKING=true after Upwork approves regular checks.',
                ! $settings['automation_enabled'] => 'Switched off in Search settings.',
                default => $base ?? $this->schema->storedLockReason('discovery'),
            }],
        ];

        return [
            'connected' => $connected,
            'test_data' => UpworkDriver::usesFixtures(),
            'last_error' => $integration->last_error,
            'access_expires_at' => $connected && ($expires = $integration->credentials['expires_at'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $expires)->toISOString() : null,
            'refresh_expires_at' => $connected ? $integration->setting('refresh_token_expires_at') : null,
            'schema' => ['checked_at' => $check['checked_at'] ?? null, 'ok' => $states->every(fn (string $state) => $state === 'passed'),
                'state' => $states->contains('missing') ? 'missing' : ($states->contains('unchecked') ? 'unchecked' : 'passed')],
            'calls' => ['used' => $usage['calls'], 'left' => max(0, $this->budget->dailyLimit() - $usage['calls']), 'limit' => $this->budget->dailyLimit(), 'reserved' => $this->budget->dailyLimit() - $this->budget->discoveryLimit()],
            'cooling_down_until' => $this->budget->coolingDownUntil()?->toISOString(),
            'capabilities' => [
                ...array_map(fn (array $row) => [...$row, 'on' => $row['reason'] === null, 'permission' => null, 'last_run_at' => null, 'last_error' => null, 'can_check' => false], $fixed),
                ...array_map(fn (string $name) => [
                    'name' => $name, 'label' => self::READS[$name][0], 'permission' => self::READS[$name][2],
                    'reason' => $reason = $this->lockReason($name), 'on' => $reason === null,
                    'last_run_at' => $integration->setting("reads.$name.last_run_at"),
                    'last_error' => $integration->setting("reads.$name.last_error"),
                    'can_check' => $reason !== null && $this->lockReason($name, access: false) === null,
                ], array_keys(self::READS)),
            ],
        ];
    }
}
