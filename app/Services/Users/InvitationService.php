<?php

namespace App\Services\Users;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Messaging\OutboundMail;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Invites a new staff member to choose a password. The email holds a link that works once and for three days,
 * never a password. Nobody but the person sees the link. Clients are not invited here: they sign in with an
 * email link they ask for themselves, and email to a client goes through the outbox.
 */
class InvitationService
{
    public const BROKER = 'invitations';

    public function __construct(private ActivityLogger $activity, private OutboundMail $mail) {}

    /** @return string sent, simulated, failed or client */
    public function send(User $user, User $actor, ?Workspace $workspace = null): string
    {
        if (! $user->is_active || $user->last_login) {
            throw ValidationException::withMessages(['user' => $user->is_active ? 'This person has signed in before. They can use Forgot password.' : 'Activate this account first.']);
        }
        if (! $this->isStaff($user)) {
            return 'client';
        }
        if (! OutboundMail::isLive()) {
            $result = 'simulated';
        } else {
            $broker = Password::broker(self::BROKER);
            if ($broker->getRepository()->recentlyCreatedToken($user)) {
                throw ValidationException::withMessages(['user' => 'An invitation was sent a moment ago. Wait a minute.']);
            }
            try {
                $url = route('password.reset', ['token' => $broker->createToken($user), 'email' => $user->email, 'invited' => 1]);
                $this->mail->send($user->email, 'Your account for the Bough Digital portal', "Hello $user->name,\n\nAn account was made for you in the Bough Digital portal. Choose your password here:\n\n$url\n\nThe link works once, for three days. After that, use Forgot password on the sign-in page.\n\nIf you did not expect this, ignore this email.");
                $result = 'sent';
                $user->forceFill(['invited_at' => now()])->save();
            } catch (Throwable $exception) {
                report($exception);
                $broker->deleteToken($user);
                $result = 'failed';
            }
        }
        $this->activity->log(ActivityEvent::UserInvited, $workspace, $actor, $user, ['name' => $user->name, 'delivery' => $result]);

        return $result;
    }

    /** After a password was chosen no other link may still work. */
    public static function forget(User $user): void
    {
        Password::broker(self::BROKER)->deleteToken($user);
        Password::broker()->deleteToken($user);
    }

    private function isStaff(User $user): bool
    {
        return $user->isSuperAdmin() || DatabaseContext::forUser($user->id, fn () => $user->memberships()->where('is_active', true)->where('role', '!=', UserRole::Client)->exists());
    }
}
