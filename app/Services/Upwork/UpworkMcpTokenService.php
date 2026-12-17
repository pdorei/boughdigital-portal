<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Support\UpworkMcpToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sanctum tokens for the Claude "Bough Upwork" connector. Each carries only
 * the upwork-mcp ability, belongs to the Super Admin who created it, is shown
 * once and can be revoked. Only their name and timestamps are ever listed.
 */
class UpworkMcpTokenService
{
    public function __construct(private ActivityLogger $activity) {}

    public function url(): string
    {
        return rtrim((string) config('app.url'), '/').'/mcp/upwork';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return PersonalAccessToken::query()
            ->with('tokenable')
            ->whereJsonContains('abilities', UpworkMcpToken::ABILITY)
            ->latest('id')
            ->get()
            ->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'owner' => $token->tokenable instanceof User ? $token->tokenable->name : null,
                'created_at' => $token->created_at?->toISOString(),
                'last_used_at' => $token->last_used_at?->toISOString(),
            ])
            ->all();
    }

    /**
     * @return string the plain token, returned once and never stored in plain text
     */
    public function create(User $user): string
    {
        $token = $user->createToken(UpworkMcpToken::NAME, [UpworkMcpToken::ABILITY]);

        $this->activity->log(ActivityEvent::UpworkMcpTokenCreated, null, $user, null, ['token_id' => $token->accessToken->id]);

        return $token->plainTextToken;
    }

    public function revoke(int $tokenId, User $user): void
    {
        $token = PersonalAccessToken::query()->whereJsonContains('abilities', UpworkMcpToken::ABILITY)->find($tokenId);

        if (! $token) {
            throw ValidationException::withMessages(['token' => 'That Upwork MCP token does not exist.']);
        }

        DB::transaction(fn () => $token->delete());

        $this->activity->log(ActivityEvent::UpworkMcpTokenRevoked, null, $user, null, ['token_id' => $tokenId]);
    }
}
