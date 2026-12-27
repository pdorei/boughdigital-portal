<?php

namespace App\Services\People;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Jobs\People\PullUpdates;
use App\Models\Client;
use App\Models\NewsItem;
use App\Models\Policy;
use App\Models\PolicyRead;
use App\Models\PolicyVersion;
use App\Models\TrainingModule;
use App\Models\TrainingResult;
use App\Models\UpdateSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Services\Documents\DocumentService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Platform\PortalDefaults;
use App\Services\Workspaces\WorkspaceStorageService;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Training modules and quizzes, policies with read confirmations, and industry updates. */
class LearningService
{
    private const FILE = ['storage_disk', 'storage_path', 'original_name', 'mime_type'];

    public function __construct(private ActivityLogger $activity, private PortalNotifier $notifier, private AiService $ai, private WorkspaceStorageService $storage, private UpdatePuller $puller) {}

    public function modules(Workspace $workspace, User $user): array
    {
        $manage = $this->allowed($user, $workspace, 'people.training.view', 'people.training.manage');
        $results = TrainingResult::query()->whereBelongsTo($workspace)->where('user_id', $user->id)->get()->keyBy('training_module_id');

        return TrainingModule::query()->whereBelongsTo($workspace)->when(! $manage, fn ($q) => $q->where('is_published', true))->orderBy('title')->get()->map(fn (TrainingModule $module) => [
            'id' => $module->id, 'title' => $module->title, 'format' => $module->format, 'published' => $module->is_published, 'verified' => $module->verified_at !== null, 'has_quiz' => ! empty($module->quiz), 'slides' => count($module->slides ?? []),
            'progress' => $results[$module->id]->progress ?? 0, 'best_score' => $results[$module->id]->best_score ?? null, 'completed' => isset($results[$module->id]) && $results[$module->id]->completed_at !== null,
        ])->all();
    }

    /** The right answers are sent only to people who write the quiz. */
    public function module(Workspace $workspace, User $user, int $id): array
    {
        $manage = $this->allowed($user, $workspace, 'people.training.view', 'people.training.manage');
        $module = TrainingModule::query()->whereBelongsTo($workspace)->when(! $manage, fn ($q) => $q->where('is_published', true))->findOrFail($id);

        return [
            ...$module->only(['id', 'title', 'format', 'body', 'video_url', 'is_published', 'score_category']), 'slides' => $module->slides ?? [], 'narration' => $module->narration ?? [], 'verified' => $module->verified_at !== null,
            'quiz' => array_map(fn ($question) => $manage ? $question : Arr::only($question, ['question', 'answers']), $module->quiz ?? []),
            'result' => TrainingResult::query()->where('training_module_id', $module->id)->where('user_id', $user->id)->first(['progress', 'best_score', 'attempts', 'completed_at']),
        ];
    }

    public function saveModule(Workspace $workspace, User $user, array $data, ?int $id = null): TrainingModule
    {
        abort_unless($user->hasPermission('people.training.manage', $workspace), 403);
        foreach ($data['quiz'] ?? [] as $index => $question) {
            if (! isset($question['answers'][$question['correct']])) {
                throw ValidationException::withMessages(["quiz.$index.correct" => 'Choose which answer is right.']);
            }
        }
        $module = $id ? TrainingModule::query()->whereBelongsTo($workspace)->findOrFail($id) : new TrainingModule(['workspace_id' => $workspace->id, 'created_by' => $user->id]);
        $module->fill(Arr::only($data, ['title', 'format', 'body', 'video_url', 'slides', 'narration', 'score_category', 'quiz', 'is_published']));
        // Compared by content: the database returns the parts of a question in another order.
        if (array_filter(['body', 'slides', 'narration', 'quiz', 'video_url'], fn ($field) => ($module->getOriginal($field) ?: null) != ($module->$field ?: null))) {
            $module->fill(['verified_at' => null, 'verified_by' => null]);
        }
        // Nobody learns from text that no one checked. An Admin who publishes says with it that they checked it.
        if ($module->is_published && ! $module->verified_at && $module->isDirty()) {
            if (! $this->mayVerify($workspace, $user)) {
                throw ValidationException::withMessages(['is_published' => 'An Admin has to check this text before it is published. Save it as a draft first.']);
            }
            $module->fill(['verified_at' => now(), 'verified_by' => $user->id]);
        }
        $module->save();
        $this->activity->log(ActivityEvent::TrainingUpdated, $workspace, $user, $module, ['title' => $module->title]);

        return $module;
    }

    /** Claude drafts an unpublished module; a person checks and publishes it. A video is slides with a spoken text, read out in the browser. */
    public function draftModule(Workspace $workspace, User $user, string $topic, string $format = 'document'): TrainingModule
    {
        abort_unless($user->hasPermission('people.training.manage', $workspace), 403);
        if (! $this->ai->isAvailable()) {
            throw ValidationException::withMessages(['topic' => 'Claude is not connected or its monthly budget is used up.']);
        }
        $text = ['type' => 'string'];
        try {
            $draft = $this->ai->json('people.training', ['topic' => $topic.match ($format) {
                'slides' => "\n\nMake it as 6 to 12 slides. Start each slide with a short title on its own line, then at most four short lines. Leave the body to a two-sentence introduction and narration empty.",
                'video' => "\n\nMake it as a narrated video of 6 to 12 slides. Start each slide with a short title on its own line, then at most three short lines. Narration holds what the speaker says, one text for each slide, 40 to 90 words. Leave the body to a two-sentence introduction.",
                default => "\n\nMake it as one text. Leave slides and narration empty.",
            }], [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'body', 'slides', 'narration', 'quiz'],
                'properties' => ['title' => $text, 'body' => $text, 'slides' => ['type' => 'array', 'items' => $text], 'narration' => ['type' => 'array', 'items' => $text], 'quiz' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['question', 'answers', 'correct'],
                    'properties' => ['question' => $text, 'answers' => ['type' => 'array', 'items' => $text], 'correct' => ['type' => 'integer']],
                ]]],
            ], $workspace->id, user: $user, maxTokens: 5000);
        } catch (ClaudeException $exception) {
            throw ValidationException::withMessages(['topic' => $exception->getMessage()]);
        }
        // Only complete questions are kept.
        $quiz = array_values(array_filter($draft['quiz'] ?? [], fn ($item) => filled($item['question'] ?? null) && count($item['answers'] ?? []) >= 2 && isset($item['answers'][$item['correct'] ?? -1])));

        $lines = fn (array $texts) => array_map(fn ($line) => mb_substr(trim((string) $line), 0, 5000), array_values($texts));
        $slides = $format === 'document' ? [] : array_slice(array_values(array_filter($lines($draft['slides'] ?? []))), 0, 100);

        return $this->saveModule($workspace, $user, ['title' => mb_substr((string) ($draft['title'] ?? $topic), 0, 200), 'format' => $format, 'body' => (string) ($draft['body'] ?? ''),
            'slides' => $slides, 'narration' => $format === 'video' ? array_slice($lines($draft['narration'] ?? []), 0, count($slides)) : [], 'quiz' => $quiz, 'is_published' => false]);
    }

    public function verifyModule(Workspace $workspace, User $user, int $id): void
    {
        abort_unless($user->hasPermission('people.training.manage', $workspace) && $this->mayVerify($workspace, $user), 403);
        TrainingModule::query()->whereBelongsTo($workspace)->findOrFail($id)->update(['verified_at' => now(), 'verified_by' => $user->id]);
    }

    private function mayVerify(Workspace $workspace, User $user): bool
    {
        return $user->roleInWorkspace($workspace)->canManageWorkspace();
    }

    /** How far someone is: every slide is a step, or the whole text when there are none, and finishing is the last step. */
    public function track(Workspace $workspace, User $user, int $id, int $slides): int
    {
        abort_unless($user->hasPermission('people.training.view', $workspace), 403);
        $module = TrainingModule::query()->whereBelongsTo($workspace)->where('is_published', true)->findOrFail($id);
        $steps = max(1, count($module->slides ?? []));
        $progress = (int) floor(100 * min($steps, max(1, $slides)) / ($steps + 1));

        return DB::transaction(function () use ($workspace, $user, $module, $progress): int {
            $result = TrainingResult::query()->createOrFirst(['training_module_id' => $module->id, 'user_id' => $user->id], ['workspace_id' => $workspace->id]);
            $result = TrainingResult::query()->lockForUpdate()->find($result->id);
            if ($progress > $result->progress) {
                $result->update(['progress' => $progress]);
            }

            return $result->progress;
        });
    }

    /** Marked here, never in the browser. A module with a quiz is complete once the quiz is passed. */
    public function submit(Workspace $workspace, User $user, int $id, ?array $answers): array
    {
        abort_unless($user->hasPermission('people.training.view', $workspace), 403);
        $module = TrainingModule::query()->whereBelongsTo($workspace)->where('is_published', true)->findOrFail($id);
        $score = null;
        $wrong = [];
        if ($module->quiz) {
            if (count($answers ?? []) !== count($module->quiz)) {
                throw ValidationException::withMessages(['answers' => 'Answer every question.']);
            }
            foreach ($module->quiz as $index => $question) {
                if ((int) ($answers[$index] ?? -1) !== (int) $question['correct']) {
                    $wrong[] = $index;
                }
            }
            $score = (int) round(100 * (count($module->quiz) - count($wrong)) / count($module->quiz));
        }
        $passed = $score === null || $score >= PortalDefaults::get('quiz_pass_percent');

        return DB::transaction(function () use ($workspace, $user, $module, $score, $passed, $wrong) {
            $result = TrainingResult::query()->createOrFirst(['training_module_id' => $module->id, 'user_id' => $user->id], ['workspace_id' => $workspace->id]);
            $result = TrainingResult::query()->lockForUpdate()->find($result->id);
            $done = $result->completed_at !== null || $passed;
            $result->update(['attempts' => $result->attempts + 1, 'best_score' => $score === null ? null : max($score, (int) $result->best_score), 'progress' => $done ? 100 : max(50, (int) $result->progress), 'completed_at' => $result->completed_at ?? ($passed ? now() : null)]);

            return ['score' => $score, 'passed' => $passed, 'wrong' => $wrong, 'pass_mark' => PortalDefaults::get('quiz_pass_percent')];
        });
    }

    public function policies(Workspace $workspace, User $user): array
    {
        $manage = $this->allowed($user, $workspace, 'people.policies.view', 'people.policies.manage');
        $role = $user->roleInWorkspace($workspace)->value;

        return Policy::query()->whereBelongsTo($workspace)->when(! $manage, fn ($q) => $q->whereNotNull('published_at')->whereJsonContains('audience', $role))
            ->with(['reads:id,policy_id,user_id,version', 'versions' => fn ($q) => $q->where('status', '!=', 'published')->with('author:id,name')])->orderBy('title')->get()->map(fn (Policy $policy) => [
                ...$policy->only(['id', 'title', 'type', 'version', 'audience', 'body']), 'published' => $policy->published_at !== null, 'updated_at' => $policy->updated_at?->toISOString(),
                'file' => $this->policyFile($workspace, $policy, $policy),
                'applies' => $policy->published_at && in_array($role, $policy->audience, true), 'read' => $policy->reads->contains(fn ($read) => $read->user_id === $user->id && $read->version === $policy->version),
                ...$manage ? [
                    'read_count' => $policy->reads->where('version', $policy->version)->count(), 'audience_count' => $this->audience($policy)->count(),
                    'waiting' => ($draft = $policy->versions->first()) ? [
                        ...$draft->only(['title', 'type', 'audience', 'body', 'version', 'status', 'note']), 'file' => $this->policyFile($workspace, $policy, $draft),
                        'by' => $draft->author?->name, 'at' => $draft->updated_at?->toISOString(), 'fingerprint' => self::fingerprint($draft), 'can_decide' => $draft->status === 'waiting' && $user->isSuperAdmin(),
                    ] : null,
                ] : [],
            ])->all();
    }

    private function policyFile(Workspace $workspace, Policy $policy, Policy|PolicyVersion $of): ?array
    {
        $query = $of instanceof PolicyVersion ? ['waiting' => 1] : [];

        return $of->storage_path ? ['name' => $of->original_name, 'url' => route('workspace.api.features.people.policies.file', ['workspace' => $workspace->slug, 'policy' => $policy->id, ...$query], false)] : null;
    }

    /** Names the exact text a Super Admin looked at, so a later change is never approved unseen. */
    private static function fingerprint(PolicyVersion $draft): string
    {
        return hash('sha256', json_encode($draft->only(['title', 'type', 'audience', 'body', 'storage_path'])));
    }

    /**
     * A Super Admin publishes at once. What anyone else saves waits for a Super Admin, and the published
     * version stays in force until then.
     */
    public function savePolicy(Workspace $workspace, User $user, array $data, ?int $id = null, ?UploadedFile $file = null): Policy
    {
        abort_unless($user->hasPermission('people.policies.manage', $workspace), 403);
        $stored = $file ? $this->storage->storePolicy($workspace->id, $file) : null;
        try {
            return $this->storePolicy($workspace, $user, $data, $id, $stored ? ['storage_disk' => $stored['disk'], 'storage_path' => $stored['path'], 'original_name' => DocumentService::displayName($file), 'mime_type' => $file->getMimeType()] : []);
        } catch (Throwable $exception) {
            $this->storage->delete($stored['disk'] ?? null, $stored['path'] ?? null);
            throw $exception;
        }
    }

    private function storePolicy(Workspace $workspace, User $user, array $data, ?int $id, array $file): Policy
    {
        return DB::transaction(function () use ($workspace, $user, $data, $id, $file) {
            $next = [...Arr::only($data, ['title', 'type', 'audience']), 'body' => $data['body'] ?? ''];
            $policy = $id ? Policy::query()->whereBelongsTo($workspace)->lockForUpdate()->findOrFail($id) : new Policy(['workspace_id' => $workspace->id, 'created_by' => $user->id, 'version' => 0]);
            $draft = $policy->exists ? $policy->versions()->where('status', '!=', 'published')->first() : null;
            // Without a new file the one that is there stays.
            $next += $file ?: ($draft ?? $policy)->only(self::FILE);
            if ($next['body'] === '' && ! $next['storage_path']) {
                throw ValidationException::withMessages(['body' => 'Write the text or choose a file.']);
            }
            if (! $policy->exists) {
                $policy->fill([...Arr::only($next, ['title', 'type', 'audience']), 'body' => ''])->save();
            }
            $draft ??= $policy->versions()->make(['workspace_id' => $workspace->id]);
            $old = $draft->only(self::FILE);
            $draft->fill([...$next, 'version' => $policy->version + 1, 'status' => 'waiting', 'created_by' => $user->id, 'decided_by' => null, 'decided_at' => null, 'note' => null])->save();
            if ($old['storage_path'] && ! in_array($old['storage_path'], [$draft->storage_path, $policy->storage_path], true)) {
                DB::afterCommit(fn () => $this->storage->delete($old['storage_disk'], $old['storage_path']));
            }
            if ($user->isSuperAdmin()) {
                return $this->publish($policy, $draft, $user);
            }
            $this->notifier->send($workspace->id, User::query()->where('role', UserRole::SuperAdmin)->where('is_active', true)->pluck('id'), 'policy.waiting', "$user->name asks you to approve a policy: {$draft->title}.", 'training?tab=policies', "$policy->id:".self::fingerprint($draft));
            $this->activity->log(ActivityEvent::PolicySubmitted, $workspace, $user, $policy, ['title' => $draft->title, 'version' => $draft->version]);

            return $policy;
        });
    }

    public function decidePolicy(Workspace $workspace, User $user, int $id, string $fingerprint, bool $approve, ?string $note): void
    {
        abort_unless($user->isSuperAdmin(), 403);
        DB::transaction(function () use ($workspace, $user, $id, $fingerprint, $approve, $note): void {
            $policy = Policy::query()->whereBelongsTo($workspace)->lockForUpdate()->findOrFail($id);
            $draft = $policy->versions()->where('status', 'waiting')->firstOrFail();
            if (! hash_equals(self::fingerprint($draft), $fingerprint)) {
                throw ValidationException::withMessages(['fingerprint' => 'This policy was changed after you opened it. Reload and read it again.']);
            }
            $author = $draft->created_by;
            if ($approve) {
                $this->publish($policy, $draft, $user);
            } else {
                $draft->update(['status' => 'declined', 'decided_by' => $user->id, 'decided_at' => now(), 'note' => $note]);
                $this->activity->log(ActivityEvent::PolicyDeclined, $workspace, $user, $policy, ['title' => $draft->title, 'version' => $draft->version]);
            }
            $this->notifier->send($workspace->id, [$author], 'policy.decided', "\"{$draft->title}\" was ".($approve ? 'approved and published.' : 'not approved.'.($note ? " $note" : '')), 'training?tab=policies', "$policy->id:$fingerprint:".now()->getTimestamp());
        });
    }

    /** New text or a new file is a new version, and everyone it applies to has to confirm it again. */
    private function publish(Policy $policy, PolicyVersion $draft, User $user): Policy
    {
        $newText = ! $policy->published_at || $draft->body !== $policy->body || $draft->storage_path !== $policy->storage_path;
        $policy->fill([...$draft->only(['title', 'type', 'audience', 'body', ...self::FILE]), 'version' => $newText ? $draft->version : $policy->version, 'published_at' => $policy->published_at ?? now()])->save();
        if ($newText) {
            $draft->update(['status' => 'published', 'decided_by' => $user->id, 'decided_at' => now(), 'note' => null]);
            $this->notifier->send($policy->workspace_id, $this->audience($policy), 'policy.updated', "Please read and confirm: {$policy->title}, version {$policy->version}.", 'training?tab=policies', "$policy->id:$policy->version");
        } else {
            // Only the name, type or audience changed. The published version stays the same one.
            $draft->delete();
        }
        $this->activity->log(ActivityEvent::PolicyPublished, $policy->workspace, $user, $policy, ['title' => $policy->title, 'version' => $policy->version]);

        return $policy;
    }

    public function downloadPolicy(Workspace $workspace, User $user, int $id, bool $waiting = false): Response
    {
        $manage = $this->allowed($user, $workspace, 'people.policies.view', 'people.policies.manage');
        abort_if($waiting && ! $manage, 404);
        $policy = Policy::query()->whereBelongsTo($workspace)->when(! $manage, fn ($q) => $q->whereNotNull('published_at')->whereJsonContains('audience', $user->roleInWorkspace($workspace)->value))->findOrFail($id);
        $file = $waiting ? $policy->versions()->where('status', '!=', 'published')->firstOrFail() : $policy;
        abort_unless($file->storage_path, 404);

        return $this->storage->downloadFile($file->storage_disk, $file->storage_path, $file->original_name);
    }

    public function confirmPolicy(Workspace $workspace, User $user, int $id, int $version): void
    {
        abort_unless($user->hasPermission('people.policies.view', $workspace), 403);
        $policy = Policy::query()->whereBelongsTo($workspace)->whereNotNull('published_at')->whereJsonContains('audience', $user->roleInWorkspace($workspace)->value)->findOrFail($id);
        if ($policy->version !== $version) {
            throw ValidationException::withMessages(['version' => 'A newer version was published. Reload and read it first.']);
        }
        PolicyRead::query()->createOrFirst(['policy_id' => $policy->id, 'user_id' => $user->id, 'version' => $version], ['workspace_id' => $workspace->id]);
        $this->activity->log(ActivityEvent::PolicyRead, $workspace, $user, $policy, ['title' => $policy->title, 'version' => $version]);
    }

    public function news(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $this->allowed($user, $workspace, 'people.updates.view', 'people.updates.manage');

        return Pagination::paginate($this->visibleNews($workspace, $user)->with(['source:id,url,type', 'client:id,name'])
            ->when($filters['tag'] ?? null, fn ($q, $tag) => $q->whereJsonContains('tags', $tag))
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->whereHas('source', fn ($s) => $s->where('type', $type)))
            ->latest('published_at')->latest('id'), $filters);
    }

    /** Client-specific items follow client access. */
    private function visibleNews(Workspace $workspace, User $user): Builder
    {
        return NewsItem::query()->whereBelongsTo($workspace)->whereNull('hidden_at')->where(fn ($q) => $q->whereNull('client_id')->orWhereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id')));
    }

    /** @return list<string> the topics someone can filter on, most used first */
    public function topics(Workspace $workspace, User $user): array
    {
        return $this->visibleNews($workspace, $user)->whereNotNull('tags')->latest('id')->limit(500)->pluck('tags')->flatten()->countBy()->sortDesc()->keys()->map(strval(...))->take(60)->values()->all();
    }

    /** Hidden rather than deleted, so the daily check does not add it again. */
    public function removeNews(Workspace $workspace, User $user, int $id): void
    {
        abort_unless($user->hasPermission('people.updates.manage', $workspace), 403);
        $item = $this->visibleNews($workspace, $user)->findOrFail($id);
        $item->update(['hidden_at' => now()]);
        $this->activity->log(ActivityEvent::UpdateRemoved, $workspace, $user, $item, ['title' => $item->title]);
    }

    public function sources(Workspace $workspace, User $user): array
    {
        return $user->hasPermission('people.updates.manage', $workspace) ? UpdateSource::query()->whereBelongsTo($workspace)->whereNull('removed_at')->withMax('items as last_item_at', 'created_at')->orderBy('url')->get(['id', 'url', 'type', 'checked_at', 'last_error'])->all() : [];
    }

    public function addSource(Workspace $workspace, User $user, string $url): UpdateSource
    {
        abort_unless($user->hasPermission('people.updates.manage', $workspace), 403);
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
        $is = fn (string $domain) => $host === $domain || str_ends_with($host, ".$domain");
        $type = $is('linkedin.com') ? 'linkedin' : ($host === 'news.google.com' ? 'google_news' : 'website');

        $source = UpdateSource::query()->createOrFirst(['workspace_id' => $workspace->id, 'url' => rtrim($url, '/')], ['type' => $type, 'created_by' => $user->id]);
        // A source that was removed before is accepted again.
        if ($source->removed_at) {
            $source->update(['removed_at' => null, 'last_error' => null]);
        }

        return $source;
    }

    /** Looks for new items now instead of tomorrow morning. */
    public function pullNow(Workspace $workspace, User $user): void
    {
        abort_unless($user->hasPermission('people.updates.manage', $workspace), 403);
        PullUpdates::dispatch($workspace->id);
    }

    public static function host(string $url): string
    {
        return preg_replace('/^www\./', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /** It is no longer read or accepted. Updates it already delivered stay until someone removes them. */
    public function removeSource(Workspace $workspace, User $user, int $id): void
    {
        abort_unless($user->hasPermission('people.updates.manage', $workspace), 403);
        $source = UpdateSource::query()->whereBelongsTo($workspace)->whereNull('removed_at')->findOrFail($id);
        $source->update(['removed_at' => now()]);
        $this->activity->log(ActivityEvent::UpdateRemoved, $workspace, $user, $source, ['title' => $source->url]);
    }

    /** Updates can only link to an accepted source. */
    public function addNews(Workspace $workspace, User $user, array $data): NewsItem
    {
        abort_unless($user->hasPermission('people.updates.manage', $workspace), 403);
        $source = UpdateSource::query()->whereBelongsTo($workspace)->whereNull('removed_at')->get()->first(fn (UpdateSource $source) => self::host($source->url) === self::host($data['url']))
            ?? throw ValidationException::withMessages(['url' => 'This address is not from an accepted source. Add the source first.']);
        $client = ! empty($data['client_id']) ? Client::query()->visibleTo($user, $workspace)->findOrFail($data['client_id'])->id : null;

        $item = NewsItem::query()->firstOrNew(['workspace_id' => $workspace->id, 'url' => $data['url']]);
        if ($item->exists && ! $item->hidden_at) {
            throw ValidationException::withMessages(['url' => 'This update is already in the list.']);
        }
        // LinkedIn offers no feed, so its posts are pasted. Claude shortens the pasted text when nobody wrote a summary.
        $written = blank($data['summary'] ?? null) && filled($data['text'] ?? null) ? $this->puller->summarise($workspace, $user, $data['title'], $data['text']) : null;
        $item->fill([
            'update_source_id' => $source->id, 'client_id' => $client, 'title' => $data['title'], 'summary' => $written['summary'] ?? $data['summary'] ?? (filled($data['text'] ?? null) ? Str::limit(Str::squish($data['text']), 300) : null),
            'summary_by' => $written ? 'claude' : null, 'tags' => ($data['tags'] ?? []) ?: ($written['tags'] ?? []), 'published_at' => now(), 'hidden_at' => null, 'created_by' => $user->id,
        ])->save();
        $source->update(['checked_at' => now()]);

        return $item;
    }

    private function audience(Policy $policy)
    {
        return collect($policy->audience)->flatMap(fn ($role) => $this->notifier->members($policy->workspace_id, UserRole::from($role)))->unique();
    }

    private function allowed(User $user, Workspace $workspace, string $view, string $manage): bool
    {
        abort_unless($user->hasPermission($view, $workspace), 403);

        return $user->hasPermission($manage, $workspace);
    }
}
