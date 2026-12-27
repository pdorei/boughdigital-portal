<?php

namespace App\Services\Retention;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * How long data of Upwork and Semrush may be kept, and whether the portal may collect it at all. Access to an API is
 * no permission to store its answers: live collection stays off until expired data is really removed.
 */
class ProviderRetention
{
    public const UPWORK = 'upwork';

    public const SEMRUSH = 'semrush';

    public const PROVIDERS = [self::UPWORK => 'Upwork', self::SEMRUSH => 'Semrush'];

    public const PREVIEW = 'preview';

    public const DELETE = 'delete';

    private const KEY = 'data_retention';

    /** @return array{mode: string, hours: int, since: ?string, removed_at: ?string, consent: ?array{reference: string, ai: bool, by: string, at: string}} */
    public static function settings(string $provider): array
    {
        $saved = self::saved()[$provider] ?? [];
        $consent = $provider === self::SEMRUSH ? ($saved['consent'] ?? null) : null;
        $most = self::limit($provider, $consent !== null);

        return [
            'mode' => $saved['mode'] ?? config('retention.default_mode'), 'hours' => max(1, min($most, (int) ($saved['hours'] ?? self::limit($provider)))),
            'since' => $saved['since'] ?? null, 'removed_at' => $saved['removed_at'] ?? null, 'consent' => $consent,
        ];
    }

    public static function limit(string $provider, bool $consent = false): int
    {
        return (int) config("retention.$provider.".($consent ? 'limit_with_consent' : 'limit'));
    }

    /** Everything received before this moment has to go. A little early, because removal runs once an hour. */
    public static function expiry(string $provider): CarbonImmutable
    {
        $hours = self::settings($provider)['hours'];

        return CarbonImmutable::now()->subMinutes((int) ($hours * 60 - min($hours * 30, config("retention.$provider.early") * 60)));
    }

    /** Why nothing may be collected from this service now, or null. */
    public static function blocked(string $provider): ?string
    {
        $settings = self::settings($provider);
        $name = self::PROVIDERS[$provider];
        if ($settings['mode'] !== self::DELETE) {
            return "$name data is not collected yet. Its terms limit how long it may be kept, so a Super Admin first switches on automatic removal under Prompts and services, Data retention.";
        }
        $last = max((string) $settings['since'], (string) $settings['removed_at']);
        if ($last !== '' && CarbonImmutable::parse($last)->lt(now()->subHours(config('retention.overdue_after')))) {
            return "$name data is not collected now, because expired data was not removed for ".config('retention.overdue_after').' hours. Check that the scheduler and the queue run.';
        }

        return null;
    }

    /** Semrush forbids its data as input for AI without written consent. This covers Claude in the portal and over MCP. */
    public static function aiMayReadSemrush(): bool
    {
        return (bool) (self::settings(self::SEMRUSH)['consent']['ai'] ?? false);
    }

    /** @param  array{mode: string, hours: int, reference?: ?string, ai?: bool}  $data */
    public function save(User $user, string $provider, array $data): void
    {
        abort_unless($user->isSuperAdmin(), 403);
        $before = self::settings($provider);
        $reference = $provider === self::SEMRUSH ? trim((string) ($data['reference'] ?? '')) : '';
        $most = self::limit($provider, $reference !== '');
        if ($data['hours'] > $most) {
            throw ValidationException::withMessages(['period' => $provider === self::UPWORK ? "Upwork allows $most hours at most." : ($reference === '' ? 'Without written consent of Semrush the longest period is '.($most / 24).' days.' : 'The longest period is '.($most / 24).' days.')]);
        }
        if (($data['ai'] ?? false) && $provider === self::SEMRUSH && $reference === '') {
            throw ValidationException::withMessages(['reference' => 'Say where the written consent of Semrush is kept.']);
        }
        $same = $reference !== '' && $before['consent'] && $before['consent']['reference'] === $reference && $before['consent']['ai'] === (bool) ($data['ai'] ?? false);
        $consent = $reference === '' ? null : ($same ? $before['consent'] : ['reference' => $reference, 'ai' => (bool) ($data['ai'] ?? false), 'by' => $user->name, 'at' => now()->toISOString()]);
        $this->put($provider, ['mode' => $data['mode'], 'hours' => $data['hours'], 'consent' => $consent, 'since' => $before['mode'] === $data['mode'] && $before['since'] ? $before['since'] : now()->toISOString()]);
        app(ActivityLogger::class)->log(ActivityEvent::RetentionUpdated, null, $user, null, ['service' => self::PROVIDERS[$provider], 'mode' => $data['mode'], 'hours' => $data['hours'], 'consent' => $consent ? $consent['reference'] : 'none', 'ai' => $consent['ai'] ?? false]);
    }

    /** Expired data was removed just now. */
    public function removed(string $provider): void
    {
        $this->put($provider, ['removed_at' => now()->toISOString()]);
    }

    private function put(string $provider, array $values): void
    {
        DB::transaction(function () use ($provider, $values): void {
            DB::table('application_settings')->insertOrIgnore(['key' => self::KEY, 'encrypted_value' => '{}', 'updated_at' => now()]);
            $all = json_decode((string) DB::table('application_settings')->where('key', self::KEY)->lockForUpdate()->value('encrypted_value'), true) ?: [];
            $all[$provider] = [...$all[$provider] ?? [], ...$values];
            // Plain settings, not secrets; the column is shared with settings that are.
            DB::table('application_settings')->where('key', self::KEY)->update(['encrypted_value' => json_encode($all), 'updated_at' => now()]);
        });
        Cache::forget('data.retention');
    }

    private static function saved(): array
    {
        return Cache::remember('data.retention', 60, fn () => json_decode((string) DB::table('application_settings')->where('key', self::KEY)->value('encrypted_value'), true) ?: []);
    }
}
