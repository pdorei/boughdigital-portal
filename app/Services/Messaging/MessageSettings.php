<?php

namespace App\Services\Messaging;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Two choices of a workspace: who answers billing messages, and where clients leave a Google review. */
class MessageSettings
{
    public function __construct(private ActivityLogger $activity) {}

    public function show(Workspace $workspace, User $user): array
    {
        abort_unless($user->can('updateSettings', $workspace), 403);

        return [
            'billing_owner_id' => $this->billingOwner($workspace)?->id, 'google_review_url' => self::reviewUrl($workspace),
            'people' => $this->people($workspace)->map(fn (User $person) => ['value' => $person->id, 'label' => $person->name])->values(),
        ];
    }

    /** @param array{billing_owner_id: ?int, google_review_url: ?string} $data */
    public function save(Workspace $workspace, User $user, array $data): void
    {
        abort_unless($user->can('updateSettings', $workspace), 403);
        if ($data['billing_owner_id'] && ! $this->people($workspace)->contains('id', $data['billing_owner_id'])) {
            throw ValidationException::withMessages(['billing_owner_id' => 'Choose an active Super Admin or an Admin of this workspace.']);
        }
        if ($data['google_review_url'] && ! self::isGoogle($data['google_review_url'])) {
            throw ValidationException::withMessages(['google_review_url' => 'Enter the review link that Google gives you, for example https://g.page/r/...']);
        }
        DB::transaction(function () use ($workspace, $user, $data) {
            $fresh = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $fresh->update(['settings' => [...$fresh->settings ?? [], 'billing_owner_id' => $data['billing_owner_id'], 'google_review_url' => $data['google_review_url']]]);
            $this->activity->log(ActivityEvent::WorkspaceSettingsUpdated, $fresh, $user, $fresh, ['fields' => ['billing_owner_id', 'google_review_url']]);
        });
        $workspace->refresh();
    }

    /** The chosen person, for as long as they may still do it. */
    public function billingOwner(Workspace $workspace): ?User
    {
        $id = $workspace->settings['billing_owner_id'] ?? null;

        return $id ? $this->people($workspace)->firstWhere('id', $id) : null;
    }

    public static function reviewUrl(Workspace $workspace): ?string
    {
        return $workspace->settings['google_review_url'] ?? null;
    }

    /** @return Collection<int, User> */
    private function people(Workspace $workspace): Collection
    {
        return DatabaseContext::forWorkspace($workspace, fn () => User::query()->where('is_active', true)->where(fn ($query) => $query->where('role', UserRole::SuperAdmin)
            ->orWhereHas('memberships', fn ($m) => $m->where('workspace_id', $workspace->id)->where('is_active', true)->where('role', UserRole::Admin)))->orderBy('name')->get(['id', 'name']));
    }

    private static function isGoogle(string $url): bool
    {
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));

        return parse_url($url, PHP_URL_SCHEME) === 'https' && preg_match('/^(g\.page|goo\.gl|maps\.app\.goo\.gl|share\.google|((www|search|maps|business)\.)?google\.(com|com\.au|co\.uk|co\.nz|ca))$/', $host) === 1;
    }
}
