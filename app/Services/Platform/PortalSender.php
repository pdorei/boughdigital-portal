<?php

namespace App\Services\Platform;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Who commercial email is from. The law asks for a real postal address, so without one nothing commercial leaves. */
class PortalSender
{
    private const KEY = 'portal_sender';

    public static function name(): string
    {
        return self::saved()['name'] ?? (string) config('portal.sender.name');
    }

    public static function address(): ?string
    {
        return (self::saved()['address'] ?? null) ?: (config('portal.sender.address') ?: null);
    }

    public function save(User $user, string $name, ?string $address): void
    {
        DB::table('application_settings')->updateOrInsert(['key' => self::KEY], ['encrypted_value' => json_encode(array_filter(['name' => trim($name), 'address' => trim((string) $address)])), 'updated_at' => now()]);
        Cache::forget('portal.sender');
        app(ActivityLogger::class)->log(ActivityEvent::DefaultsUpdated, null, $user, null, ['fields' => ['sender_name', 'sender_address']]);
    }

    /** @return array{name?: string, address?: string} */
    private static function saved(): array
    {
        return Cache::rememberForever('portal.sender', fn () => json_decode((string) DB::table('application_settings')->where('key', self::KEY)->value('encrypted_value'), true) ?: []);
    }
}
