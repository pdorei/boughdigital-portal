<?php

namespace App\Services\Auth;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\MagicLink;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Sign-in links for Client accounts only: 15 minutes, one use, and only the latest link works. */
class MagicLinkService
{
    private const MINUTES = 15;

    public function __construct(private ActivityLogger $activity) {}

    /** Says nothing about whether the address has an account. */
    public function request(string $email, ?string $ip): void
    {
        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
        if (! $user || ! $this->eligible($user)) {
            return;
        }
        $token = Str::random(64);
        MagicLink::query()->where('user_id', $user->id)->whereNull('used_at')->update(['expires_at' => now()]);
        MagicLink::query()->create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(self::MINUTES), 'requested_ip' => $ip]);
        $url = route('magic-link.show', ['token' => $token]);
        // After the response, so the answer takes as long for an unknown address. A sign-in email, not client correspondence.
        dispatch(fn () => Mail::raw("Use this link to sign in to the client portal. It works once and expires in 15 minutes.\n\n$url\n\nIf you did not ask for it, ignore this email.", fn ($message) => $message->to($user->email)->subject('Your sign-in link')))->afterResponse();
    }

    public function consume(string $token): ?User
    {
        return DB::transaction(function () use ($token) {
            $link = MagicLink::query()->where('token_hash', hash('sha256', $token))->whereNull('used_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $link || ! $this->eligible($link->user)) {
                return null;
            }
            $link->update(['used_at' => now()]);
            $this->activity->log(ActivityEvent::MagicLinkUsed, null, $link->user, $link->user, ['name' => $link->user->name]);

            return $link->user;
        });
    }

    /** Every active membership must be a Client one: staff access is never reachable by email link alone. */
    private function eligible(User $user): bool
    {
        if (! $user->is_active || $user->isSuperAdmin()) {
            return false;
        }
        $roles = DatabaseContext::forUser($user->id, fn () => $user->activeWorkspaces()->get())->map(fn ($workspace) => $workspace->pivot->role);

        return $roles->isNotEmpty() && $roles->every(fn ($role) => $role === UserRole::Client->value);
    }
}
