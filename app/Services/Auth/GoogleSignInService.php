<?php

namespace App\Services\Auth;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Google sign-in for existing staff accounts of one Google Workspace domain.
 * It never creates an account, and Client accounts cannot use it.
 */
class GoogleSignInService
{
    public static function isConfigured(): bool
    {
        return filled(config('portal.google.client_id')) && filled(config('portal.google.client_secret')) && filled(config('portal.google.domain'));
    }

    /** @return array{url: string, state: string, verifier: string, nonce: string} */
    public function begin(): array
    {
        $state = Str::random(40);
        $verifier = Str::random(64);
        $nonce = Str::random(32);

        return ['state' => $state, 'verifier' => $verifier, 'nonce' => $nonce, 'url' => 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('portal.google.client_id'), 'redirect_uri' => route('google.callback'), 'response_type' => 'code', 'scope' => 'openid email profile', 'state' => $state, 'nonce' => $nonce,
            'hd' => config('portal.google.domain'), 'prompt' => 'select_account', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        ])];
    }

    public function user(string $code, string $verifier, string $nonce): User
    {
        try {
            $response = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('portal.google.client_id'), 'client_secret' => config('portal.google.client_secret'), 'code' => $code, 'code_verifier' => $verifier, 'grant_type' => 'authorization_code', 'redirect_uri' => route('google.callback'),
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['email' => 'Google did not answer. Try again in a moment, or sign in with your password.']);
        }
        // The token comes straight from Google over TLS, so its claims are checked without fetching signing keys.
        $claims = json_decode((string) base64_decode(strtr(explode('.', (string) $response->json('id_token'))[1] ?? '', '-_', '+/')), true) ?: [];
        $valid = $response->successful()
            && in_array($claims['iss'] ?? null, ['https://accounts.google.com', 'accounts.google.com'], true)
            && ($claims['aud'] ?? null) === config('portal.google.client_id')
            && hash_equals($nonce, (string) ($claims['nonce'] ?? ''))
            && (int) ($claims['exp'] ?? 0) > now()->timestamp
            && ($claims['email_verified'] ?? false) === true
            // The domain claim, not the address, proves the account belongs to the Workspace.
            && ($claims['hd'] ?? null) === config('portal.google.domain')
            && filled($claims['sub'] ?? null);
        if (! $valid) {
            $this->refuse();
        }

        $user = User::query()->where('google_id', $claims['sub'])->first() ?? User::query()->whereNull('google_id')->whereRaw('lower(email) = ?', [mb_strtolower($claims['email'])])->first();
        if (! $user || ! $user->is_active || ! $this->isStaff($user)) {
            $this->refuse();
        }
        if (! $user->google_id) {
            $user->forceFill(['google_id' => $claims['sub']])->save();
        }

        return $user;
    }

    private function isStaff(User $user): bool
    {
        return $user->isSuperAdmin() || DatabaseContext::forUser($user->id, fn () => $user->activeWorkspaces()->wherePivot('role', '!=', UserRole::Client->value)->exists());
    }

    private function refuse(): never
    {
        throw ValidationException::withMessages(['email' => 'This Google account cannot sign in here. Use your staff account, or ask an administrator.']);
    }
}
