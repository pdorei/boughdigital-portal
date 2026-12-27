<?php

namespace App\Services\Auth;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Time-based one-time codes (RFC 6238: SHA-1, six digits, 30 seconds) and single-use recovery codes. */
class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(private ActivityLogger $activity) {}

    /** Super Admins, and anyone who is an Admin of an active workspace. */
    public function isRequiredFor(User $user): bool
    {
        return config('portal.require_two_factor') && ($user->isSuperAdmin() || $user->activeWorkspaces()->wherePivot('role', UserRole::Admin->value)->exists());
    }

    public function isEnabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null;
    }

    /** Until when an Admin may still work without it. Null means there is no time left to give. */
    public function graceUntil(User $user): ?Carbon
    {
        return $user->two_factor_grace_from?->copy()->addDays(max(0, config('portal.two_factor_grace_days')));
    }

    /** True once an Admin may open nothing but the setup page. */
    public function isBlocked(User $user): bool
    {
        if ($this->isEnabled($user) || ! $this->isRequiredFor($user)) {
            return false;
        }

        // Before the migration has run nobody could have been given time, so nobody is shut out.
        return ! $this->graceUntil($user)?->isFuture()
            && (array_key_exists('two_factor_grace_from', $user->getAttributes()) || Schema::hasColumn('users', 'two_factor_grace_from'));
    }

    /** @return array{until: string, days: int}|null what the reminder says, while there is time left */
    public function reminder(User $user): ?array
    {
        if ($this->isEnabled($user) || ! $this->isRequiredFor($user) || ! ($until = $this->graceUntil($user))?->isFuture()) {
            return null;
        }

        return ['until' => $until->toISOString(), 'days' => (int) ceil(now()->diffInDays($until))];
    }

    public function begin(User $user): array
    {
        if ($this->isEnabled($user)) {
            throw ValidationException::withMessages(['code' => 'Two-factor authentication is already on.']);
        }
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_last_step' => null])->save();
        $issuer = rawurlencode(config('app.name'));

        return ['secret' => $secret, 'uri' => "otpauth://totp/$issuer:".rawurlencode($user->email)."?secret=$secret&issuer=$issuer"];
    }

    /** Turns it on only once the app has proved it works. The recovery codes are shown this one time. */
    public function confirm(User $user, string $code): array
    {
        if ($this->isEnabled($user) || ! $user->two_factor_secret || ! $this->verifyCode($user, $code)) {
            throw ValidationException::withMessages(['code' => 'That code is not right. Check the time on your phone and try again.']);
        }
        // Remember-me cookies from before this moment never passed a code step.
        $user->forceFill(['two_factor_confirmed_at' => now(), 'remember_token' => Str::random(60)]);
        $codes = $this->newRecoveryCodes($user);
        $this->activity->log(ActivityEvent::TwoFactorEnabled, null, $user, $user, ['name' => $user->name]);

        return $codes;
    }

    /** Replaces every recovery code. The old ones stop working. */
    public function regenerateRecoveryCodes(User $user): array
    {
        if (! $this->isEnabled($user)) {
            throw ValidationException::withMessages(['code' => 'Two-factor authentication is not on.']);
        }
        $codes = $this->newRecoveryCodes($user);
        $this->activity->log(ActivityEvent::RecoveryCodesRenewed, null, $user, $user, ['name' => $user->name]);

        return $codes;
    }

    public function recoveryCodesLeft(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    private function newRecoveryCodes(User $user): array
    {
        $codes = array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, 8));
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn ($code) => hash('sha256', $code), $codes)])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        if ($this->isRequiredFor($user)) {
            throw ValidationException::withMessages(['password' => 'Two-factor authentication is required for your role.']);
        }
        $this->clear($user);
        $this->activity->log(ActivityEvent::TwoFactorDisabled, null, $user, $user, ['name' => $user->name]);
    }

    /**
     * Recovery for someone who lost both phone and codes: a Super Admin for
     * another person, or the console command. No new time is given, so an Admin
     * sets it up again right after the next sign-in.
     */
    public function reset(User $user, ?User $actor = null): void
    {
        if ($actor && (! $actor->isSuperAdmin() || $actor->is($user))) {
            throw new AuthorizationException('Only another Super Admin can reset this.');
        }
        $this->clear($user);
        $this->activity->log(ActivityEvent::TwoFactorReset, null, $actor, $user, ['name' => $user->name]);
    }

    private function clear(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null, 'two_factor_grace_from' => null, 'remember_token' => Str::random(60)])->save();
    }

    /** At sign-in: an app code or an unused recovery code. */
    public function verify(User $user, string $code): bool
    {
        return $this->verifyCode($user, $code) || $this->useRecoveryCode($user, $code);
    }

    /** Each code works once, even within its 30 seconds. */
    private function verifyCode(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        return DB::transaction(function () use ($user, $code) {
            $fresh = User::query()->lockForUpdate()->findOrFail($user->id);
            $now = intdiv(now()->timestamp, 30);
            foreach ([$now, $now - 1, $now + 1] as $step) {
                if ($step > (int) $fresh->two_factor_last_step && hash_equals(self::codeFor($fresh->two_factor_secret, $step), $code)) {
                    $fresh->forceFill(['two_factor_last_step' => $step])->save();
                    $user->refresh();

                    return true;
                }
            }

            return false;
        });
    }

    private function useRecoveryCode(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code) {
            $fresh = User::query()->lockForUpdate()->findOrFail($user->id);
            $codes = $fresh->two_factor_recovery_codes ?? [];
            $index = array_search(hash('sha256', Str::lower(trim($code))), $codes, true);
            if ($index === false) {
                return false;
            }
            unset($codes[$index]);
            $fresh->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
            $this->activity->log(ActivityEvent::RecoveryCodeUsed, null, $fresh, $fresh, ['name' => $fresh->name, 'left' => count($codes)]);

            return true;
        });
    }

    public static function codeFor(string $secret, int $step): string
    {
        $bits = implode('', array_map(fn ($char) => str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT), str_split($secret)));
        $key = implode('', array_map(fn ($byte) => chr(bindec($byte)), array_filter(str_split($bits, 8), fn ($byte) => strlen($byte) === 8)));
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0xF;

        return str_pad((string) ((unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF) % 1_000_000), 6, '0', STR_PAD_LEFT);
    }
}
