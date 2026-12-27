<?php

namespace App\Services\Clients;

use App\Enums\ActivityEvent;
use App\Enums\BillingModel;
use App\Enums\ClientStatus;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\LinkRecord;
use App\Models\OutboxMessage;
use App\Models\SalesType;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\DateTime\DateTimePreferenceService;
use App\Services\Workspaces\WorkspaceStorageService;
use App\Support\Pagination;
use App\Support\Tenancy\DatabaseContext;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClientService
{
    /** "How we deliver" options. */
    public const DELIVERY_METHODS = ['Google Doc', 'Word document', 'Upwork message', 'Google Sheet', 'Email', 'VA upload to WordPress'];

    private const PROFILE_FIELDS = ['country', 'industry', 'sales_type_id', 'start_date', 'ended_at', 'team_leader_id', 'lead_writer_id', 'delivery_method', 'monthly_word_allowance', 'show_writer_names', 'other_domains', 'registration_number', 'phone', 'address', 'mailing_address', 'allow_uploads', 'folders'];

    private const AUDITED_FIELDS = ['name', 'slug', 'website_url', 'status'];

    public function __construct(private ActivityLogger $activity, private WorkspaceStorageService $storage, private TeamLeaderService $leaders, private DateTimePreferenceService $dates) {}

    /**
     * A grant permits a name and website only. Never load internal metadata,
     * counts or related resources for the external directory.
     *
     * @return list<array{name: string, website_url: ?string}>
     */
    public function directory(Workspace $workspace, User $user, ?int $id = null, ?string $slug = null): array
    {
        Gate::forUser($user)->authorize('viewDirectory', [Client::class, $workspace]);
        $clients = Client::query()->whereBelongsTo($workspace)
            ->whereIn('clients.id', $user->grantedClients($workspace->id)->select('clients.id'))
            ->when($id !== null, fn ($query) => $query->whereKey($id))
            ->when($slug !== null, fn ($query) => $query->where('slug', $slug))
            ->orderBy('name')->get(['name', 'website_url']);

        abort_if(($id !== null || $slug !== null) && $clients->isEmpty(), 404);

        return $clients->map(function (Client $client) {
            // Do not forward embedded credentials, fragments or query parameters.
            $url = preg_split('/[?#]/', (string) $client->website_url, 2)[0];
            $safe = filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true)
                && parse_url($url, PHP_URL_USER) === null;

            return ['name' => $client->name, 'website_url' => $safe ? $url : null];
        })->all();
    }

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = ClientStatus::tryFrom((string) ($filters['status'] ?? ''));

        $query = Client::query()
            ->whereBelongsTo($workspace)
            ->visibleTo($user, $workspace)
            ->with(['teamLeader:id,name', 'leadWriter:id,name', 'salesType:id,name'])
            ->withCount([
                'documents',
                'tasks',
                'tasks as open_tasks_count' => fn ($query) => $query->where('status', '!=', TaskStatus::Completed),
            ])
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('website_url', "%{$search}%")))
            ->when($status, fn ($query) => $query->where('status', $status))
            // The same rule as Client::isNew().
            ->when(($filters['status'] ?? '') === 'new', fn ($query) => $query->where('status', ClientStatus::Active)->where('start_date', '>', now()->subDays(60)))
            ->when(BillingModel::tryFrom((string) ($filters['billing'] ?? '')), function ($query, $billing) use ($user, $workspace): void {
                abort_unless($user->hasPermission('commercial.terms.view', $workspace), 403);
                $query->whereHas('commercial', fn ($terms) => $terms->where('billing_model', $billing));
            })
            ->orderBy('name');

        if (($filters['team_leader'] ?? '') === 'missing') {
            abort_unless($user->roleInWorkspace($workspace)?->canManageWorkspace(), 403);
            $this->leaders->missing($query);
        }

        $page = Pagination::paginate($query, $filters);
        $problems = $this->leaders->problems($page->getCollection());
        $page->getCollection()->each(fn (Client $client) => $client->setRelation('teamLeaderProblem', collect([$problems[$client->id]])));

        return $page;
    }

    public function findInWorkspace(Workspace $workspace, int $id): Client
    {
        return Client::query()->whereBelongsTo($workspace)->findOrFail($id);
    }

    public function findBySlug(Workspace $workspace, string $slug): Client
    {
        return Client::query()->whereBelongsTo($workspace)->where('slug', $slug)->firstOrFail();
    }

    public function create(Workspace $workspace, User $user, array $data, string $source = 'portal'): Client
    {
        abort_unless($user->can('create', [Client::class, $workspace]), 403);
        // Without a start date a client would never count as new. An empty one is a choice.
        $data += ['start_date' => now($this->dates->workspaceBusinessPreferences($workspace)['timezone'])->toDateString()];
        $profile = $this->profileFields($workspace, $user, $data);
        $client = DB::transaction(fn () => $this->grantOwners(Client::query()->create([
            ...$profile,
            'created_by' => $user->id,
            'workspace_id' => $workspace->id,
            'name' => $data['name'],
            'slug' => $this->slugFor($workspace, $data['slug'] ?? null, $data['name']),
            'website_url' => $data['website_url'] ?? null,
            'status' => $data['status'] ?? ClientStatus::Active,
            'metadata' => $data['metadata'] ?? [],
        ]), $user));

        $this->activity->log(ActivityEvent::ClientCreated, $workspace, $user, $client, $this->auditSnapshot($client), $source);

        return $client;
    }

    public function update(Client $client, User $user, array $data, string $source = 'portal'): Client
    {
        abort_unless($user->can('update', $client), 403);
        $before = $this->auditSnapshot($client);

        if (filled($data['slug'] ?? null)) {
            $data['slug'] = $this->slugFor($client->workspace, $data['slug'], $client->name, $client->id);
        } else {
            unset($data['slug']);
        }

        $client->fill([...Arr::only($data, ['name', 'slug', 'website_url', 'status', 'metadata']), ...$this->profileFields($client->workspace, $user, $data, $client)]);
        $statusChanged = $client->isDirty('status');
        // Choosing the same Team Leader again repairs a client they could no longer open.
        $chosen = ! empty($data['team_leader_id']) && $user->roleInWorkspace($client->workspace)?->canManageWorkspace() && $this->leaders->problem($client) !== null;
        DB::transaction(function () use ($client, $user, $chosen): void {
            $client->save();
            $this->grantOwners($client, $user, $chosen);
        });

        $this->activity->log($this->updateEvent($client, $statusChanged), $client->workspace, $user, $client, [
            'name' => $client->name,
            'before' => $before,
            'after' => $this->auditSnapshot($client),
        ], $source);

        return $client;
    }

    /**
     * Only clients without delivery history can be deleted; everything else is
     * archived so tasks, documents and activity stay intact.
     */
    public function delete(Client $client, User $user, string $source = 'portal'): void
    {
        abort_unless($user->can('delete', $client), 403);
        $has = fn (Closure $check) => DatabaseContext::forWorkspace($client->workspace_id, $check);
        if ($has(fn () => $client->tasks()->exists() || $client->documents()->exists())) {
            throw ValidationException::withMessages([
                'client' => 'This client has tasks or documents. Archive it instead so its history is kept.',
            ]);
        }

        // Checked for the whole workspace, so history the person cannot see still protects the client.
        if ($has(fn () => $client->invoices()->exists() || $client->articles()->whereNotNull('stage')->exists() || OutboxMessage::query()->whereBelongsTo($client)->exists() || LinkRecord::query()->whereBelongsTo($client)->exists())) {
            throw ValidationException::withMessages(['client' => 'This client has invoices, delivery work, emails or recorded links. Archive it instead so its history is kept.']);
        }

        // Competitors and the AI configuration are removed with the client by the
        // database; their logo files are cleaned up once the rows are gone.
        $logos = $client->competitors()->whereNotNull('logo_path')->get(['logo_disk', 'logo_path']);

        DB::transaction(function () use ($client, $user, $source): void {
            $this->activity->log(ActivityEvent::ClientDeleted, $client->workspace, $user, $client, $this->auditSnapshot($client), $source);

            $client->delete();
        });

        $logos->each(fn ($logo) => $this->storage->delete($logo->logo_disk, $logo->logo_path));
    }

    /** Details added for delivery and sales. Choosing who owns a client is for workspace managers only. */
    private function profileFields(Workspace $workspace, User $user, array $data, ?Client $client = null): array
    {
        $fields = Arr::only($data, self::PROFILE_FIELDS);
        if (isset($fields['other_domains'])) {
            $fields['other_domains'] = array_values(array_unique(array_map(fn (string $domain) => mb_strtolower(trim(preg_replace('/^https?:\/\//i', '', trim($domain)), '/')), $fields['other_domains'])));
        }
        foreach (['team_leader_id' => UserRole::TeamLeader, 'lead_writer_id' => UserRole::Writer] as $field => $role) {
            if (! array_key_exists($field, $fields) || (int) $fields[$field] === (int) $client?->$field) {
                unset($fields[$field]);

                continue;
            }
            abort_unless($user->roleInWorkspace($workspace)?->canManageWorkspace(), 403);
            if ($fields[$field] && User::query()->find($fields[$field])?->roleInWorkspace($workspace) !== $role) {
                throw ValidationException::withMessages([$field => "Choose an active {$role->label()} of this workspace."]);
            }
        }
        if (! empty($fields['sales_type_id']) && ! SalesType::query()->whereBelongsTo($workspace)->whereKey($fields['sales_type_id'])->exists()) {
            throw ValidationException::withMessages(['sales_type_id' => 'Choose a sales type of this workspace.']);
        }

        return $fields;
    }

    /** The people responsible for a client can open it. Taking the role away later leaves the grant for an Admin to review. */
    private function grantOwners(Client $client, User $actor, bool $chosen = false): Client
    {
        foreach (['team_leader_id', 'lead_writer_id'] as $field) {
            if (! $client->$field || ! ($client->wasRecentlyCreated || $client->wasChanged($field) || ($chosen && $field === 'team_leader_id'))) {
                continue;
            }
            $owner = User::query()->findOrFail($client->$field);
            if (! $owner->grantedClients($client->workspace_id)->whereKey($client->id)->exists()) {
                $owner->clientAccess()->attach($client->id, ['workspace_id' => $client->workspace_id]);
            }
            $this->activity->log(ActivityEvent::ClientUpdated, $client->workspace, $actor, $client, ['name' => $client->name, 'fields' => [$field], 'user' => $owner->name, 'client_access' => 'granted']);
        }
        if (! $client->wasRecentlyCreated && ($client->wasChanged('team_leader_id') || $chosen)) {
            $this->leaders->refresh(collect([$client]), $actor);
        }

        return $client;
    }

    private function updateEvent(Client $client, bool $statusChanged): ActivityEvent
    {
        if (! $statusChanged) {
            return ActivityEvent::ClientUpdated;
        }

        return $client->status === ClientStatus::Archived ? ActivityEvent::ClientArchived : ActivityEvent::ClientRestored;
    }

    private function slugFor(Workspace $workspace, ?string $requested, string $name, ?int $ignoreId = null): string
    {
        if (filled($requested)) {
            $slug = Str::slug($requested);

            if ($slug === '' || $this->slugTaken($workspace, $slug, $ignoreId)) {
                throw ValidationException::withMessages([
                    'slug' => $slug === '' ? 'The slug must contain letters or numbers.' : 'That slug is already used by another client in this workspace.',
                ]);
            }

            return $slug;
        }

        $base = Str::slug($name) ?: 'client';
        $slug = $base;

        for ($suffix = 2; $this->slugTaken($workspace, $slug, $ignoreId); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }

    private function slugTaken(Workspace $workspace, string $slug, ?int $ignoreId): bool
    {
        return Client::query()
            ->whereBelongsTo($workspace)
            ->where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    private function auditSnapshot(Client $client): array
    {
        return collect($client->only(self::AUDITED_FIELDS))
            ->map(fn ($value) => $value instanceof ClientStatus ? $value->value : $value)
            ->all();
    }
}
