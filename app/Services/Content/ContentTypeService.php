<?php

namespace App\Services\Content;

use App\Enums\ActivityEvent;
use App\Enums\ContentType;
use App\Models\Article;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceContentType;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\ClientService;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a workspace writes and how each type is made: what the brief needs, the
 * steps, how it is delivered and the quality check. The standard types come
 * from ContentType; a row changes one or adds a new one.
 */
class ContentTypeService
{
    private const FIELDS = ['brief', 'steps', 'delivered_as', 'quality_check'];

    /** Parts of a brief that can have a starting text. */
    public const BRIEF_PARTS = ['summary', 'audience', 'tone', 'outline', 'information_gain', 'client_data', 'links'];

    /** What a brief can be required to have, besides its parts. */
    public const BRIEF_FACTS = ['primary_keyword', 'word_target', 'due_date'];

    /** What a piece can be required to have before it is released and published. The live address is always needed. */
    public const PUBLISH_NEEDS = ['primary_keyword' => 'a main keyword', 'meta_title' => 'a page title for search engines', 'meta_description' => 'a description for search engines', 'slug' => 'a page address', 'draft_doc_url' => 'a link to the document'];

    /**
     * How every type works until somebody changes it. The release by the client's Team Leader is
     * not in this list: it can never be switched off.
     */
    public const RULES = ['required_brief' => [], 'brief_template' => [], 'article_template' => null, 'quality_prompt' => null, 'checklist' => [], 'ai_check' => true, 'client_review' => true, 'va_upload' => true, 'delivery_methods' => [], 'publish_needs' => []];

    /** How the standard types are made until a workspace writes its own process. */
    private const STANDARD = [
        ContentType::Article->value => ['Keyword cluster, outline, sources, internal links', 'AI check, TL edit, client review', 'Google Doc, Word, WP upload', '5-category score'],
        ContentType::Blog->value => ['Keyword cluster, outline, sources, internal links', 'AI check, TL edit, client review', 'Google Doc, Word, WP upload', '5-category score'],
        ContentType::LandingPage->value => ['Goal, offer, proof, CTA, schema', 'AI check, TL edit, client review', 'Google Doc, WP upload', '5-category score'],
        ContentType::CategoryPage->value => ['Goal, offer, proof, CTA, schema', 'AI check, TL edit, client review', 'Google Doc, WP upload', '5-category score'],
        ContentType::Comparison->value => ['Client, competitor, audience, sources, screenshots', 'AI check, TL edit, client review', 'Google Doc, Word, WP upload', '5-category score'],
        ContentType::WhitePaper->value => ['Thesis, data, chapters', 'Fact check, TL edit, design', 'PDF', '5-category score'],
        ContentType::Social->value => ['Platform mix, templates', 'TL edit, design, approval', 'Scheduled posts', '3-point check'],
        ContentType::Video->value => ['Format, length, hook, shot list', 'TL edit, approval, edit', 'Script + video', '3-point check'],
        ContentType::Podcast->value => ['Outline, guest questions, show notes', 'Record, edit, notes check', 'Audio/video + notes', '3-point check'],
        ContentType::Webcast->value => ['Outline, guest questions, show notes', 'Record, edit, notes check', 'Audio/video + notes', '3-point check'],
        ContentType::Email->value => ['Segment, goal, subject lines', 'TL edit, approval', 'HTML draft', '3-point check'],
    ];

    /** @var array<int, Collection<string, WorkspaceContentType>> */
    private array $rows = [];

    public function __construct(private ActivityLogger $activity) {}

    /** @return list<array{value: string, label: string, brief: ?string, steps: ?string, delivered_as: ?string, quality_check: ?string, description: ?string, rules: array<string, mixed>, points_missing: bool, is_active: bool, is_standard: bool}> */
    public function all(Workspace|int $workspace): array
    {
        $rows = $this->rows($workspace instanceof Workspace ? $workspace->id : $workspace);
        $standard = Arr::mapWithKeys(ContentType::cases(), fn (ContentType $type) => [$type->value => $type->label()]);
        $added = $rows->diffKeys($standard)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map->name->all();

        return Arr::map(array_keys([...$standard, ...$added]), function (string $key) use ($rows, $standard) {
            $process = isset($rows[$key]) ? $rows[$key]->only(self::FIELDS) : array_combine(self::FIELDS, self::STANDARD[$key] ?? [null, null, null, null]);
            $rules = self::complete($rows[$key]->rules ?? null);

            return [
                'value' => $key, 'label' => $rows[$key]->name ?? $standard[$key], 'description' => $rows[$key]->description ?? null, ...$process, 'rules' => $rules,
                // The check is named, but nobody has entered what it looks at.
                'points_missing' => self::namesPoints($process['quality_check']) && ! $rules['checklist'],
                'is_active' => $rows[$key]->is_active ?? true, 'is_standard' => isset($standard[$key]),
            ];
        });
    }

    /** @return array<string, mixed> the rules a new piece of this type gets */
    public function rules(int $workspaceId, ?string $key): array
    {
        return self::complete($key ? $this->rows($workspaceId)->get($key)?->rules : null);
    }

    /** @return array<string, mixed> the rules this piece was started with, whatever its type says today */
    public static function rulesOf(Article $article): array
    {
        return self::complete($article->type_rules);
    }

    /** @return array<string, string> the parts of the brief somebody wrote; a starting text that was not touched does not count */
    public static function writtenBrief(Article $article): array
    {
        $template = self::rulesOf($article)['brief_template'];

        return array_filter($article->brief ?? [], fn ($text, $part) => filled($text) && trim((string) $text) !== trim((string) ($template[$part] ?? '')), ARRAY_FILTER_USE_BOTH);
    }

    /** @return list<string> how this piece may be delivered */
    public static function deliveryMethods(Article $article): array
    {
        $rules = self::rulesOf($article);

        return array_values(array_filter(ClientService::DELIVERY_METHODS, fn (string $method) => (! $rules['delivery_methods'] || in_array($method, $rules['delivery_methods'], true)) && ($rules['va_upload'] || $method !== 'VA upload to WordPress')));
    }

    /** The standard process names a "3-point check" without saying what the points are. */
    public static function namesPoints(?string $check): bool
    {
        return preg_match('/\b\d+-point check/i', (string) $check) === 1;
    }

    private static function complete(?array $rules): array
    {
        return [...self::RULES, ...array_intersect_key($rules ?? [], self::RULES)];
    }

    /** @return list<string> types that may be chosen for new work, and the one the record already has */
    public function keys(Workspace|int $workspace, ?string $current = null): array
    {
        return array_column(array_filter($this->all($workspace), fn (array $type) => $type['is_active'] || $type['value'] === $current), 'value');
    }

    public function label(?int $workspaceId, string $key): string
    {
        return ($workspaceId ? $this->rows($workspaceId)->get($key)?->name : null) ?? ContentType::tryFrom($key)?->label() ?? Str::headline($key);
    }

    public function save(Workspace $workspace, User $user, array $data, ?string $key = null): void
    {
        abort_unless($user->hasPermission('workspace.settings.update', $workspace), 403);
        $current = $this->all($workspace);
        abort_if($key !== null && ! in_array($key, array_column($current, 'value'), true), 404);
        $taken = array_filter($current, fn (array $type) => $type['value'] !== $key && Str::lower($type['label']) === Str::lower($data['name']));
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'There is already a type with this name.']);
        }
        // The key never changes, so pieces keep their type when it is renamed.
        $key ??= $this->newKey($data['name'], array_column($current, 'value'));
        $fields = Arr::only($data, ['name', 'description', 'brief', 'steps', 'delivered_as', 'quality_check', 'is_active']);
        if (isset($data['rules'])) {
            $fields['rules'] = $this->clean([...$this->rules($workspace->id, $key), ...array_intersect_key($data['rules'], self::RULES)]);
        }
        $type = WorkspaceContentType::query()->updateOrCreate(['workspace_id' => $workspace->id, 'key' => $key], $fields);
        unset($this->rows[$workspace->id]);
        $this->activity->log(ActivityEvent::ContentTypeSaved, $workspace, $user, $type, ['name' => $type->name]);
    }

    private function clean(array $rules): array
    {
        $rules['brief_template'] = array_filter((array) $rules['brief_template'], filled(...));
        $rules['checklist'] = array_values(array_unique(array_filter(array_map(fn ($point) => Str::squish((string) $point), (array) $rules['checklist']))));
        foreach (['required_brief', 'delivery_methods', 'publish_needs'] as $list) {
            $rules[$list] = array_values(array_unique((array) $rules[$list]));
        }

        return $rules;
    }

    private function newKey(string $name, array $taken): string
    {
        $base = Str::limit(Str::slug($name, '_') ?: 'type', 34, '');
        for ($key = $base, $next = 2; in_array($key, $taken, true); $next++) {
            $key = "{$base}_$next";
        }

        return $key;
    }

    /** @return Collection<string, WorkspaceContentType> */
    private function rows(int $workspaceId): Collection
    {
        return $this->rows[$workspaceId] ??= WorkspaceContentType::query()->where('workspace_id', $workspaceId)->get()->keyBy('key');
    }
}
