<?php

namespace App\Services\Content;

use App\Enums\ActivityEvent;
use App\Enums\ContentCalendarStatus;
use App\Enums\ContentType;
use App\Models\Client;
use App\Models\ContentCalendarEntry;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\ClientReleaseService;
use App\Services\Content\Concerns\ChecksContentRelations;
use App\Services\Delivery\PiecePerformance;
use App\Support\KeywordList;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Without a person the change comes from the client's connected tracker sheet. */
class ContentCalendarService
{
    use ChecksContentRelations;

    private const EDITABLE_FIELDS = [
        'title', 'target_keyword', 'secondary_keywords', 'content_pillar_id', 'article_id', 'assigned_writer_id',
        'status', 'content_type', 'search_intent', 'due_date', 'publish_date', 'notes', 'angle', 'topic',
        ...self::PLANNING,
    ];

    /** What the strategy says about a piece, as in the calendars of our clients. */
    public const PLANNING = ['persona', 'funnel_stage', 'business_goal', 'search_volume', 'keyword_difficulty', 'word_target', 'meta_title', 'meta_description', 'schema_markup', 'faq', 'internal_links', 'optimisation_url'];

    private const RELATIONS = ['pillar:id,name,color', 'writer:id,name', 'article:id,client_id,assigned_writer_id,title,status,stage,visible_to_client,word_count,brief,expected_volume,published_url,published_at,primary_keyword,secondary_keywords,brief_doc_url,draft_doc_url', 'article.generations'];

    /** Where an entry sits in the calendar: its publish date, or its due date until one is chosen. */
    private const ON = 'coalesce(publish_date, due_date)';

    public function __construct(private ActivityLogger $activity, private PiecePerformance $pieces, private ClientReleaseService $releases) {}

    public function list(Client $client, User $user, array $filters = []): LengthAwarePaginator
    {
        $page = Pagination::paginate($this->filtered($client, $user, $filters)
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('content_type', (string) $type))
            ->orderByRaw(self::ON.' asc nulls last')
            ->orderByRaw('due_date asc nulls last')
            ->orderBy('id'), $filters);
        if ($user->hasPermission('reporting.performance.view', $client->workspace_id)) {
            $this->withResults($client, $page->getCollection());
        }

        return $page;
    }

    /** @return array<string, int> entries of each type under the same filters */
    public function typeCounts(Client $client, User $user, array $filters = []): array
    {
        return $this->filtered($client, $user, $filters)->toBase()->select('content_type', DB::raw('count(*) as total'))->groupBy('content_type')->pluck('total', 'content_type')->map(fn ($total) => (int) $total)->all();
    }

    /** Every entry under the same filters, for a spreadsheet. */
    public function forExport(Client $client, User $user, array $filters, int $limit): Collection
    {
        return $this->filtered($client, $user, $filters)->with('article:id,client_id,meta_title,meta_description,word_count,word_target,draft_doc_url,published_url,published_at')
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('content_type', (string) $type))
            ->orderByRaw(self::ON.' asc nulls last')->orderBy('id')->limit($limit)->get();
    }

    /** How the target keyword of each entry does now. */
    private function withResults(Client $client, Collection $entries): void
    {
        $keywords = $client->trackedKeywords()->whereIn('keyword', $entries->pluck('target_keyword')->filter()->map(fn ($keyword) => mb_strtolower(trim($keyword)))->unique())->with(['positions' => fn ($query) => $query->orderBy('date')])->get()->keyBy('keyword');
        $results = $this->pieces->forPieces($entries->pluck('article')->filter()->values());
        foreach ($entries as $entry) {
            $keyword = $keywords[mb_strtolower(trim((string) $entry->target_keyword))] ?? null;
            $last = $keyword?->positions->last();
            $entry->setRelation('results', collect(['volume' => $entry->article?->expected_volume ?? $keyword?->volume, 'position' => $last?->position, 'measured' => $last !== null, 'clicks' => $results[$entry->article_id]['clicks'] ?? null, 'enquiries' => $results[$entry->article_id]['enquiries'] ?? null]));
        }
    }

    private function filtered(Client $client, User $user, array $filters): HasMany
    {
        if (! empty($filters['pillar'])) {
            abort_unless($user->hasPermission('delivery.pillars.view', $client->workspace_id), 403);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        $status = ContentCalendarStatus::tryFrom((string) ($filters['status'] ?? ''));
        $writer = ($filters['writer'] ?? null) === 'me' ? $user->id : ($filters['writer'] ?? null);

        return $client->calendarEntries()
            ->with(self::RELATIONS)
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('title', "%{$search}%")
                ->orWhereLike('target_keyword', "%{$search}%")))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($writer, fn ($query) => $query->where('assigned_writer_id', (int) $writer))
            ->when($filters['pillar'] ?? null, fn ($query, $pillar) => $query->where('content_pillar_id', (int) $pillar))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereRaw(self::ON.' >= ?', [$from]))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereRaw(self::ON.' <= ?', [$to]));
    }

    public function findForClient(Client $client, int $id): ContentCalendarEntry
    {
        return $client->calendarEntries()->with(self::RELATIONS)->findOrFail($id)->setRelation('client', $client);
    }

    public function create(Client $client, ?User $user, array $data, string $source = 'portal'): ContentCalendarEntry
    {
        $this->authorizeReferences($client, $user, $data);

        return DB::transaction(function () use ($client, $user, $data, $source) {
            $entry = $client->calendarEntries()->create([
                ...$this->prepare($client, $data),
                'workspace_id' => $client->workspace_id,
                'status' => $data['status'] ?? ContentCalendarStatus::Planned,
                'content_type' => $data['content_type'] ?? ContentType::Article,
            ])->setRelation('client', $client);

            $this->log(ActivityEvent::CalendarEntryCreated, $entry, $user, $source, ['status' => $entry->status->value]);

            return $this->showToClient($entry, $user);
        });
    }

    public function update(ContentCalendarEntry $entry, ?User $user, array $data, string $source = 'portal'): ContentCalendarEntry
    {
        $this->authorizeReferences($entry->client, $user, $data);

        return DB::transaction(function () use ($entry, $user, $data, $source) {
            // The Team Leader may be releasing the plan at this moment.
            $client = $entry->client;
            Client::query()->lockForUpdate()->find($client->id);
            $this->readVisibility($entry);
            $entry->fill($this->prepare($client, $data, $entry));
            $changed = array_keys($entry->getDirty());
            $leads = $user && $client->team_leader_id === $user->id;
            // Dates follow by themselves. Other words are something new to show, unless the Team Leader wrote them.
            $reworded = $entry->isDirty(['title', 'target_keyword']);
            if ($reworded && ! $leads) {
                $entry->visible_to_client = false;
            }
            $entry->save();

            if ($changed !== []) {
                $this->log(ActivityEvent::CalendarEntryUpdated, $entry, $user, $source, ['fields' => $changed]);
            }
            if ($leads) {
                $this->releases->settlePlan($client);
            } elseif ($reworded || array_intersect(['status', 'article_id'], $changed)) {
                $this->releases->requestPlan($client, $user, [$entry->id]);
            }

            return $entry->load(self::RELATIONS);
        });
    }

    /** Shows a planned entry when the client's Team Leader asks; anyone else only puts it before them. */
    public function showToClient(ContentCalendarEntry $entry, ?User $user): ContentCalendarEntry
    {
        $this->releases->requestPlan($entry->client, $user, [$entry->id]);
        $this->readVisibility($entry);

        return $entry->load(self::RELATIONS);
    }

    private function readVisibility(ContentCalendarEntry $entry): void
    {
        $entry->visible_to_client = (bool) ContentCalendarEntry::query()->whereKey($entry->id)->value('visible_to_client');
        $entry->syncOriginalAttribute('visible_to_client');
    }

    public function delete(ContentCalendarEntry $entry, User $user, string $source = 'portal'): void
    {
        DB::transaction(function () use ($entry, $user, $source): void {
            $this->log(ActivityEvent::CalendarEntryDeleted, $entry, $user, $source);

            $entry->delete();
            $this->releases->settlePlan($entry->client);
        });
    }

    private function authorizeReferences(Client $client, ?User $user, array $data): void
    {
        foreach (['article_id' => 'delivery.articles.view', 'content_pillar_id' => 'delivery.pillars.view'] as $field => $permission) {
            if (array_key_exists($field, $data)) {
                abort_unless($user?->hasPermission($permission, $client->workspace_id) ?? false, 403);
            }
        }
    }

    private function prepare(Client $client, array $data, ?ContentCalendarEntry $entry = null): array
    {
        $attributes = Arr::only($data, self::EDITABLE_FIELDS);

        if (array_key_exists('content_pillar_id', $attributes)) {
            $attributes['content_pillar_id'] = $this->pillarId($client, $attributes['content_pillar_id']);
        }

        if (array_key_exists('assigned_writer_id', $attributes)) {
            $attributes['assigned_writer_id'] = $this->writerId($client, $attributes['assigned_writer_id']);
        }

        if (array_key_exists('article_id', $attributes)) {
            $attributes['article_id'] = $this->articleId($client, $attributes['article_id'], $entry);
        }

        if (array_key_exists('secondary_keywords', $attributes)) {
            $attributes['secondary_keywords'] = KeywordList::clean($attributes['secondary_keywords']);
        }

        return $attributes;
    }

    /**
     * An article can fulfil only one calendar entry.
     */
    private function articleId(Client $client, mixed $id, ?ContentCalendarEntry $entry): ?int
    {
        if (blank($id)) {
            return null;
        }

        if (! $client->articles()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['article_id' => 'Choose an article of this client.']);
        }

        $linkedElsewhere = $client->calendarEntries()
            ->where('article_id', $id)
            ->when($entry, fn ($query) => $query->whereKeyNot($entry->id))
            ->exists();

        if ($linkedElsewhere) {
            throw ValidationException::withMessages(['article_id' => 'That article is already linked to another calendar entry.']);
        }

        return (int) $id;
    }

    private function log(ActivityEvent $event, ContentCalendarEntry $entry, ?User $user, string $source, array $details = []): void
    {
        $this->activity->log($event, $entry->client->workspace, $user, $entry, ['title' => $entry->title, ...$details], $source);
    }
}
