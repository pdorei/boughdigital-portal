<?php

namespace App\Services\Links;

use App\Enums\ActivityEvent;
use App\Models\Client;
use App\Models\LinkProspect;
use App\Models\LinkRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\DateTime\DateTimePreferenceService;
use App\Support\DomainName;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Websites that may link to clients, and the links obtained. The list belongs to
 * the workspace; a link is only shown to people who can open the client it is for.
 */
class LinkProspectService
{
    private const FIELDS = ['website', 'industry', 'authority', 'location', 'contact_name', 'contact_email', 'notes'];

    public function __construct(private ActivityLogger $activity, private DateTimePreferenceService $dates) {}

    public static function prospectRules(): array
    {
        return [
            'website' => ['required', 'string', 'max:255'], 'industry' => ['nullable', 'string', 'max:120'], 'authority' => ['nullable', 'integer', 'between:0,100'], 'location' => ['nullable', 'string', 'max:120'],
            'contact_name' => ['nullable', 'string', 'max:160'], 'contact_email' => ['nullable', 'email', 'max:254'], 'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public static function linkRules(): array
    {
        return [
            'client_id' => ['required', 'integer'], 'link_url' => ['required', 'url:http,https', 'max:2048'], 'target_url' => ['nullable', 'url:http,https', 'max:2048'], 'link_type' => ['required', 'string', 'max:60'],
            'obtained_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:tomorrow'], 'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public static function filterRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'], 'industry' => ['nullable', 'string', 'max:120'], 'location' => ['nullable', 'string', 'max:120'], 'authority_min' => ['nullable', 'integer', 'between:0,100'],
            'has_given_link' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function search(Workspace $workspace, User $user, array $filters): LengthAwarePaginator
    {
        $this->allow($user, 'view', $workspace);
        $visible = fn ($query) => $query->whereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id'));
        $like = fn (string $text) => '%'.addcslashes(trim($text), '%_\\').'%';
        $given = $filters['has_given_link'] ?? null;

        return Pagination::paginate(LinkProspect::query()->whereBelongsTo($workspace)
            ->when($filters['search'] ?? null, fn ($query, $text) => $query->whereAny(['website', 'industry', 'location'], 'ilike', $like($text)))
            ->when($filters['industry'] ?? null, fn ($query, $text) => $query->whereLike('industry', $like($text)))
            ->when($filters['location'] ?? null, fn ($query, $text) => $query->whereLike('location', $like($text)))
            ->when(isset($filters['authority_min']), fn ($query) => $query->where('authority', '>=', (int) $filters['authority_min']))
            ->when($given !== null, fn ($query) => filter_var($given, FILTER_VALIDATE_BOOLEAN) ? $query->whereHas('links', $visible) : $query->whereDoesntHave('links', $visible))
            ->with(['links' => fn ($query) => $visible($query)->with('client:id,name')->latest('obtained_on')->latest('id')])
            ->orderByRaw('authority desc nulls last')->orderBy('website'), $filters);
    }

    public function find(Workspace $workspace, int $id): LinkProspect
    {
        return LinkProspect::query()->whereBelongsTo($workspace)->findOrFail($id);
    }

    public function save(Workspace $workspace, User $user, array $data, ?LinkProspect $prospect = null): LinkProspect
    {
        $this->allow($user, $prospect ? 'update' : 'create', $workspace);
        $website = DomainName::normalize($data['website']) ?? throw ValidationException::withMessages(['website' => 'Enter a website, such as example.com.']);
        // A link belongs to the website it was found on.
        if ($prospect && $website !== $prospect->website && $prospect->links()->exists()) {
            throw ValidationException::withMessages(['website' => 'Links of this website are recorded. Add the other website as a new one.']);
        }
        $values = [...Arr::only($data, self::FIELDS), 'website' => $website];

        try {
            // In its own transaction, so a refused row does not break the one around it.
            $saved = LinkProspect::query()->getConnection()->transaction(function () use ($prospect, $values, $workspace, $user): LinkProspect {
                if ($prospect) {
                    return tap($prospect)->update($values);
                }

                return LinkProspect::query()->create([...$values, 'workspace_id' => $workspace->id, 'created_by' => $user->id]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['website' => 'This website is already in the list.']);
        }
        $this->activity->log($prospect ? ActivityEvent::LinkProspectUpdated : ActivityEvent::LinkProspectCreated, $workspace, $user, $saved, ['name' => $website]);

        return $saved;
    }

    public function delete(Workspace $workspace, User $user, LinkProspect $prospect): void
    {
        $this->allow($user, 'delete', $workspace);
        if ($prospect->links()->exists()) {
            throw ValidationException::withMessages(['website' => 'Links of this website are recorded, so it stays in the list.']);
        }
        $prospect->delete();
        $this->activity->log(ActivityEvent::LinkProspectDeleted, $workspace, $user, $prospect, ['name' => $prospect->website]);
    }

    /** The client must be one this person can open; the caller resolves it. */
    public function addLink(LinkProspect $prospect, Client $client, User $user, array $data, string $source = 'portal'): LinkRecord
    {
        $this->allow($user, 'create', $prospect->workspace);
        abort_unless($client->workspace_id === $prospect->workspace_id && $user->can('view', $client), 404);
        $host = DomainName::normalize($data['link_url']);
        if ($host !== $prospect->website && ! str_ends_with((string) $host, ".{$prospect->website}")) {
            throw ValidationException::withMessages(['link_url' => "The page with the link must be on {$prospect->website}."]);
        }

        try {
            $link = LinkRecord::query()->getConnection()->transaction(fn () => LinkRecord::query()->create([
                ...Arr::only($data, ['link_url', 'target_url', 'link_type', 'notes']), 'obtained_on' => $data['obtained_on'] ?? $this->today($prospect->workspace),
                'workspace_id' => $prospect->workspace_id, 'link_prospect_id' => $prospect->id, 'client_id' => $client->id, 'created_by' => $user->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['link_url' => 'This link is already recorded for this client.']);
        }
        $this->activity->log(ActivityEvent::LinkRecorded, $prospect->workspace, $user, $client, ['name' => $prospect->website, 'url' => $link->link_url], $source);

        return $link->setRelation('client', $client);
    }

    public function removeLink(Workspace $workspace, User $user, LinkRecord $link): void
    {
        $this->allow($user, 'delete', $workspace);
        abort_unless($user->can('view', $link->client), 404);
        $link->delete();
        $this->activity->log(ActivityEvent::LinkRemoved, $workspace, $user, $link->client, ['name' => $link->prospect->website, 'url' => $link->link_url]);
    }

    /** Contact details only for people who may change the list. */
    public function row(LinkProspect $prospect, User $user, Workspace $workspace): array
    {
        $contact = $user->hasPermission('operations.competitors.update', $workspace) ? ['contact_name', 'contact_email', 'notes'] : [];

        return [...$prospect->only(['id', 'website', 'industry', 'authority', 'location', ...$contact]), 'links' => $prospect->links->map($this->link(...))->values()->all()];
    }

    public function link(LinkRecord $link): array
    {
        return [...$link->only(['id', 'link_url', 'target_url', 'link_type', 'notes']), 'obtained_on' => $link->obtained_on->toDateString(), 'client' => $link->client->only(['id', 'name'])];
    }

    private function today(Workspace $workspace): string
    {
        return now($this->dates->workspaceBusinessPreferences($workspace)['timezone'])->toDateString();
    }

    private function allow(User $user, string $action, Workspace $workspace): void
    {
        abort_unless($user->hasPermission("operations.competitors.$action", $workspace), 403);
    }
}
