<?php

namespace App\Services\Delivery;

use App\Enums\ArticleStage;
use App\Enums\ContentType;
use App\Enums\SocialPlatform;
use App\Jobs\Delivery\GenerateContent;
use App\Models\Article;
use App\Models\Client;
use App\Models\ContentCalendarEntry;
use App\Models\ContentGeneration;
use App\Models\User;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Clients\ClientAiConfigService;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\GoogleDocsService;
use App\Services\Connectors\ServiceConnections;
use App\Services\Content\CalendarPlanner;
use App\Services\Content\ContentTypeService;
use App\Services\Semrush\SemrushData;
use App\Services\Web\PageUnavailable;
use App\Services\Web\WebsiteReader;
use App\Support\KeywordList;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One click writes a brief, a draft or a content plan. Claude works in the
 * background; the answer is stored where people work on it. Text somebody
 * wrote is only replaced when they said so, and always stays in the history.
 */
class ContentGenerator
{
    /** Parts of a brief and the most each may hold, as in the brief form. */
    private const BRIEF = ['summary' => 10000, 'audience' => 2000, 'tone' => 500, 'outline' => 20000, 'information_gain' => 5000, 'client_data' => 5000, 'links' => 5000];

    /** After this long a run that never reported back counts as lost. */
    private const LOST_AFTER_MINUTES = 15;

    public function __construct(
        private AiService $ai,
        private DeliveryWorkflowService $workflow,
        private ClientAiConfigService $clientSettings,
        private ContentTypeService $types,
        private CalendarPlanner $planner,
        private GoogleDocsService $documents,
        private ServiceConnections $connections,
        private WebsiteReader $websites,
    ) {}

    /** From a line in the calendar: starts the piece when needed, then writes its brief. */
    public function briefForEntry(User $user, ContentCalendarEntry $entry, bool $replace = false): ContentGeneration
    {
        $this->ensureAvailable();
        $article = $entry->article ?? $this->workflow->startFromCalendar($user, $entry);
        if (! $article->stage) {
            $article = $this->workflow->start($user, $article);
        }

        return $this->request($user, $article, 'brief', $replace);
    }

    public function request(User $user, Article $article, string $kind, bool $replace = false): ContentGeneration
    {
        $this->authorize($user, $article, $kind);
        $this->ensureAvailable();
        if ($problem = $this->notReady($article, $kind)) {
            throw ValidationException::withMessages(['stage' => $problem]);
        }
        if (! $replace && $this->hasWork($article, $kind)) {
            throw ValidationException::withMessages(['replace' => $kind === 'brief' ? 'This piece already has a brief. Confirm that it may be replaced.' : 'This piece already has text. Confirm that it may be replaced.']);
        }

        return $this->queue(['workspace_id' => $article->workspace_id, 'client_id' => $article->client_id, 'article_id' => $article->id, 'user_id' => $user->id, 'kind' => $kind, 'replace' => $replace, 'base_revision' => $article->revision]);
    }

    /** One post per platform from a page of the client's own website. Posting them stays work for a person. */
    public function requestPosts(User $user, Article $article, string $url, bool $replace = false): ContentGeneration
    {
        $this->authorize($user, $article, 'posts');
        $this->ensureAvailable();
        if ($article->content_type?->value !== ContentType::Social->value) {
            throw ValidationException::withMessages(['url' => 'Only a piece of the type Social can hold posts.']);
        }
        $this->ownPage($article->client, $url);
        if ($problem = $this->notReady($article, 'posts')) {
            throw ValidationException::withMessages(['stage' => $problem]);
        }
        if (! $replace && $this->hasWork($article, 'posts')) {
            throw ValidationException::withMessages(['replace' => 'This piece already has text. Confirm that it may be replaced.']);
        }

        return $this->queue(['workspace_id' => $article->workspace_id, 'client_id' => $article->client_id, 'article_id' => $article->id, 'user_id' => $user->id, 'kind' => 'posts', 'replace' => $replace, 'base_revision' => $article->revision, 'input' => ['url' => $url]]);
    }

    /** @param array{months: int, pieces?: ?int, notes?: ?string} $options */
    public function requestPlan(User $user, Client $client, array $options): ContentGeneration
    {
        $this->planner->authorize($client, $user);
        $this->ensureAvailable();
        $this->planner->months($client, $options['months'], $options['pieces'] ?? null);
        if ($this->planner->choices($client, forAi: true)->isEmpty()) {
            throw ValidationException::withMessages(['client' => $this->planner->choices($client)->isEmpty() ? 'There are no keywords left to plan from. Import keywords under Performance first.'
                : 'Claude may not read keywords that came from Semrush. Follow the ones you want under Performance, or plan from the gap analysis.']);
        }

        return $this->queue(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'user_id' => $user->id, 'kind' => 'plan', 'input' => $options]);
    }

    /** What the page shows while it waits, and afterwards. */
    public function show(ContentGeneration $generation): array
    {
        if ($generation->isOpen() && $generation->updated_at->lt(now()->subMinutes(self::LOST_AFTER_MINUTES))) {
            $this->fail($generation->id, 'This took too long and was stopped. Nothing was changed. Try again.');
            $generation->refresh();
        }

        return [...$generation->only(['id', 'kind', 'status', 'message', 'article_id']), 'result' => $generation->result, 'at' => $generation->created_at->toISOString()];
    }

    public function run(int $id): void
    {
        // Claimed once: a job delivered twice finds nothing to do.
        if (! ContentGeneration::query()->whereKey($id)->where('status', 'queued')->update(['status' => 'running', 'updated_at' => now()])) {
            return;
        }
        $generation = ContentGeneration::query()->with(['client.workspace', 'client.aiConfig', 'article.client.workspace', 'user'])->findOrFail($id);
        $user = $generation->user;
        try {
            // Rights may have changed since the click.
            abort_unless($user?->is_active, 403);
            [$result, $message] = match ($generation->kind) {
                'brief' => $this->brief($generation, $user),
                'draft' => $this->draft($generation, $user),
                'plan' => $this->plan($generation, $user),
                'posts' => $this->posts($generation, $user),
            };
            $generation->update(['status' => 'done', 'result' => $result, 'message' => $message, 'prompt_version_id' => $this->ai->usedVersionId(), 'finished_at' => now()]);
        } catch (ClaudeException|ValidationException $exception) {
            $this->fail($id, $exception->getMessage());
        }
    }

    public function fail(int $id, string $message): void
    {
        ContentGeneration::query()->whereKey($id)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed', 'message' => Str::limit($message, 480), 'finished_at' => now(), 'updated_at' => now()]);
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function brief(ContentGeneration $generation, User $user): array
    {
        $article = $generation->article;
        $this->authorize($user, $article, 'brief');
        $parts = array_keys(self::BRIEF);
        $entry = $article->calendarEntry;
        $answer = $this->ai->json('delivery.brief', [
            ...$this->about($article), 'audience' => $article->brief['audience'] ?? null, 'tone' => $article->brief['tone'] ?? null,
            'topic' => $entry?->topic ?? $article->pillar?->name, 'angle' => $entry?->angle, 'notes' => $entry?->notes,
            'published' => $article->client->articles()->where('stage', ArticleStage::Published)->whereNotNull('published_url')->latest('published_at')->limit(30)->get(['title', 'published_url'])->map(fn ($piece) => "$piece->title: $piece->published_url")->implode("\n") ?: null,
        ], ['type' => 'object', 'additionalProperties' => false, 'required' => $parts, 'properties' => array_fill_keys($parts, ['type' => 'string'])], $article->workspace_id, $article->client, $user, GenerateContent::class, 8000, $article->id);

        $brief = Arr::map(self::BRIEF, fn (int $limit, string $part) => mb_substr(trim((string) ($answer[$part] ?? '')), 0, $limit));
        if (blank($brief['summary']) && blank($brief['outline'])) {
            throw ValidationException::withMessages(['brief' => 'Claude returned an empty brief. Nothing was changed. Try again.']);
        }
        $article = $this->workflow->placeBrief($user, $article, $brief, $generation->replace, $this->ai->usedVersionId());

        return [['parts' => array_keys(array_filter($brief))], trim('The brief is ready. Check it before the writer starts. '.$this->document($article, $user, 'brief'))];
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function draft(ContentGeneration $generation, User $user): array
    {
        $article = $generation->article;
        $this->authorize($user, $article, 'draft');
        $words = min(6000, max(300, (int) ($article->word_target ?: 1200)));
        $text = self::clean($this->ai->text($article->content_type?->value === ContentType::Comparison->value ? 'delivery.comparison' : 'delivery.draft', [...$this->about($article), 'brief' => $this->briefText($article)], $article->workspace_id, $article->client, $user, GenerateContent::class, min(16000, $words * 2 + 1500), $article->id), $article->title);
        if ($text === '') {
            throw ValidationException::withMessages(['draft' => 'Claude returned an empty draft. Nothing was changed. Try again.']);
        }
        try {
            $article = $this->workflow->placeDraft($user, $article, $text, (int) $generation->base_revision, $generation->replace);
        } catch (ValidationException $exception) {
            // Somebody wrote in the meantime. Their text stays; this one can be read and copied.
            return [['text' => $text, 'placed' => false], $exception->getMessage()];
        }

        return [['placed' => true, 'words' => $article->word_count], trim('The draft is in the editor. Check every fact before you use it. '.$this->document($article, $user, 'draft'))];
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function posts(ContentGeneration $generation, User $user): array
    {
        $article = $generation->article;
        $this->authorize($user, $article, 'posts');
        try {
            $page = $this->websites->read((string) ($generation->input['url'] ?? ''));
        } catch (PageUnavailable $exception) {
            throw ValidationException::withMessages(['url' => 'The page could not be read. '.$exception->getMessage()]);
        }
        // The page may have sent the reader on to somebody else's site.
        $this->ownPage($article->client, $page['url']);
        $platforms = SocialPlatform::cases();
        $keys = array_column($platforms, 'value');
        $answer = $this->ai->json('delivery.social_posts', [
            ...$this->about($article), 'brief' => $this->briefText($article) ?: null, 'page_url' => $page['url'], 'page_title' => $page['title'], 'page_text' => $page['text'],
            'limits' => implode("\n", array_map(fn (SocialPlatform $platform) => "$platform->value: at most {$platform->limit()} characters", $platforms)),
        ], ['type' => 'object', 'additionalProperties' => false, 'required' => $keys, 'properties' => array_fill_keys($keys, ['type' => 'string'])], $article->workspace_id, $article->client, $user, GenerateContent::class, 4000, $article->id);

        $texts = Arr::mapWithKeys($platforms, fn (SocialPlatform $platform) => [$platform->value => trim(preg_replace(['/^#{1,6} +/m', '/\R{2,}/'], ['', "\n"], (string) ($answer[$platform->value] ?? '')))]);
        if (! array_filter($texts)) {
            throw ValidationException::withMessages(['posts' => 'Claude returned no posts. Nothing was changed. Try again.']);
        }
        $body = implode("\n", array_map(fn (SocialPlatform $platform) => "## {$platform->label()}\n{$texts[$platform->value]}", $platforms));
        try {
            $this->workflow->placeDraft($user, $article, $body, (int) $generation->base_revision, $generation->replace);
        } catch (ValidationException $exception) {
            return [['text' => $body, 'placed' => false, 'url' => $page['url']], $exception->getMessage()];
        }
        $long = array_filter($platforms, fn (SocialPlatform $platform) => $platform->length($texts[$platform->value]) > $platform->limit());

        return [['placed' => true, 'url' => $page['url']], 'The posts are in the editor. Check every fact before you use them.'.($long ? ' Too long: '.implode(', ', array_map(fn (SocialPlatform $platform) => $platform->label(), $long)).'.' : '')];
    }

    /** Only pages of this client's own sites are read, so nobody else's text is turned into their posts. */
    private function ownPage(Client $client, string $url): void
    {
        $host = fn (?string $address) => preg_replace('/^www\./', '', mb_strtolower((string) parse_url(str_contains((string) $address, '://') ? (string) $address : "https://$address", PHP_URL_HOST)));
        $own = array_filter(array_map($host, [$client->website_url, ...$client->other_domains ?? []]));
        if (! in_array($host($url), $own, true)) {
            throw ValidationException::withMessages(['url' => $own ? 'Choose a page of the client\'s own website: '.implode(', ', $own).'.' : 'Add the website of this client to its profile first.']);
        }
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function plan(ContentGeneration $generation, User $user): array
    {
        $client = $generation->client;
        $this->planner->authorize($client, $user);
        $choices = $this->planner->choices($client, forAi: true);
        $months = $this->planner->months($client, (int) ($generation->input['months'] ?? 1), $generation->input['pieces'] ?? null);
        $types = collect($this->types->all($client->workspace_id))->where('is_active', true)->pluck('label', 'value');
        $pillars = $client->contentPillars()->where('active', true)->pluck('name');
        $text = ['type' => 'string'];
        $answer = $this->ai->json('delivery.plan', [
            'client' => $client->name, 'industry' => $client->industry, 'guidelines' => $this->clientSettings->asText($client), 'notes' => $generation->input['notes'] ?? null,
            'pillars' => $pillars->implode(', ') ?: 'none yet', 'types' => $types->keys()->implode(', '),
            'months' => collect($months)->map(fn (array $month, int $index) => 'Month '.($index + 1).", {$month['label']}: {$month['room']} pieces")->implode("\n"),
            'existing' => $client->calendarEntries()->where('status', '!=', 'cancelled')->latest('id')->limit(100)->pluck('title')->implode("\n") ?: 'none',
            'keywords' => $choices->map(fn (array $row) => implode(' | ', [$row['keyword'], 'volume '.($row['volume'] ?? 'not known'), 'difficulty '.($row['difficulty'] ?? 'not known'), 'intent '.($row['intent'] ?: 'not known'), 'position '.($row['position'] ?? 'none'), $row['why']]))->implode("\n"),
        ], [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['summary', 'pieces'],
            'properties' => ['summary' => $text, 'pieces' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'keyword', 'secondary_keywords', 'topic', 'pillar', 'intent', 'content_type', 'month', 'why', 'angle'],
                'properties' => ['title' => $text, 'keyword' => $text, 'secondary_keywords' => ['type' => 'array', 'items' => $text], 'topic' => $text, 'pillar' => $text, 'intent' => ['type' => 'string', 'enum' => ['informational', 'commercial', 'transactional', 'navigational']], 'content_type' => ['type' => 'string', 'enum' => $types->keys()->all()], 'month' => ['type' => 'integer'], 'why' => $text, 'angle' => $text],
            ]]],
        ], $client->workspace_id, $client, $user, GenerateContent::class, 12000);

        $pieces = $this->planner->proposal($client, $answer['pieces'] ?? [], $choices, $months, $types->keys()->all());
        if (! $pieces) {
            throw ValidationException::withMessages(['plan' => 'Claude proposed nothing that fits the keywords of this client. Try again, or plan from the gap analysis.']);
        }

        return [['summary' => Str::limit(trim((string) ($answer['summary'] ?? '')), 2000), 'pieces' => $pieces, 'months' => array_column($months, 'label')], count($pieces).' pieces proposed. Nothing is saved until you accept them.'];
    }

    /** What every prompt about a piece gets to know. */
    private function about(Article $article): array
    {
        $type = collect($this->types->all($article->workspace_id))->firstWhere('value', $article->content_type?->value ?? ContentType::Article->value);
        $rules = ContentTypeService::rulesOf($article);
        $templates = array_filter(['Brief template' => collect($rules['brief_template'])->map(fn ($text, $part) => Str::headline($part).": $text")->implode("\n"), 'Article template' => $rules['article_template']]);
        $keywords = SemrushData::forAi($article->client->trackedKeywords()->whereIn('keyword', KeywordList::clean([$article->primary_keyword, ...$article->secondary_keywords ?? []]) ?? [])->get());

        return [
            'client' => $article->client->name, 'industry' => $article->client->industry, 'country' => $article->client->country, 'website' => $article->client->website_url, 'guidelines' => $this->clientSettings->asText($article->client),
            'title' => $article->title, 'type' => $type['label'] ?? null, 'process' => collect(['Brief' => 'brief', 'Steps' => 'steps', 'Quality check' => 'quality_check'])->filter(fn ($field) => filled($type[$field] ?? null))->map(fn ($field, $label) => "$label: {$type[$field]}")->concat(Arr::map($templates, fn ($text, $label) => "$label:\n$text"))->implode("\n") ?: null,
            'keyword' => $article->primary_keyword, 'keywords' => implode(', ', array_filter([$article->primary_keyword, ...$article->secondary_keywords ?? []])),
            'figures' => $keywords->map(fn ($row) => "$row->keyword: ".($row->volume === null ? 'volume not known' : "$row->volume searches a month").($row->difficulty === null ? '' : ", difficulty $row->difficulty"))->implode("\n") ?: null,
            'intent' => $article->search_intent?->value, 'word_target' => $article->word_target,
        ];
    }

    private function briefText(Article $article): string
    {
        return collect(self::BRIEF)->keys()->filter(fn ($part) => filled($article->brief[$part] ?? null))->map(fn ($part) => Str::headline($part).":\n".$article->brief[$part])->implode("\n\n");
    }

    /** Pieces are stored one line per paragraph, with "- " for lists, and the title apart. */
    public static function clean(string $text, string $title): string
    {
        $text = trim(preg_replace('/^```\w*\n|\n```$/', '', trim(str_replace("\r\n", "\n", $text))));
        $lines = preg_split('/\n+/', $text);
        if ($lines && preg_match('/^# (.+)$/', $lines[0], $match)) {
            array_shift($lines);
        } elseif ($lines && Str::lower(trim($lines[0], '* ')) === Str::lower($title)) {
            array_shift($lines);
        }

        return trim(implode("\n", array_map(fn ($line) => preg_replace(['/^(\s*)[*•] /u', '/^#{4,} /', '/^# /'], ['$1- ', '### ', '## '], rtrim($line)), $lines)));
    }

    /** With Google connected the text is also put in a document. A failure there never undoes the text. */
    private function document(Article $article, User $user, string $kind): string
    {
        if ($article->{"{$kind}_doc_url"}) {
            return 'The linked Google Doc still has the earlier text.';
        }
        if (! $user->hasPermission('delivery.workflow.manage', $article->workspace_id) || ! $this->connections->allows('drive.file', $article->workspace_id)) {
            return '';
        }
        try {
            ServiceConnections::ensureLive();
            $this->documents->create($article, $user, $kind);

            return 'A Google Doc was made as well.';
        } catch (ConnectorException|ValidationException $exception) {
            return 'No Google Doc was made: '.$exception->getMessage();
        }
    }

    private function authorize(User $user, Article $article, string $kind): void
    {
        abort_unless($article->stage && ($kind === 'brief' ? $this->workflow->mayManage($user, $article) : $user->can('update', $article)), 403);
    }

    private function notReady(Article $article, string $kind): ?string
    {
        return match (true) {
            $kind === 'brief' && $article->stage->isDone() => 'This piece is approved. Reopen it before changing the brief.',
            $kind === 'draft' && $article->stage === ArticleStage::NotStarted => 'Mark the brief as ready first. The draft is written from it.',
            $kind === 'posts' && $article->stage === ArticleStage::NotStarted => 'Mark the brief as ready first.',
            $kind === 'draft' && blank($article->brief['summary'] ?? null) && blank($article->brief['outline'] ?? null) => 'Write the brief first. The draft is written from it.',
            default => null,
        };
    }

    private function hasWork(Article $article, string $kind): bool
    {
        return $kind === 'brief' ? ContentTypeService::writtenBrief($article) !== [] : trim(strip_tags((string) $article->content_body)) !== '';
    }

    private function ensureAvailable(): void
    {
        if (! $this->ai->isAvailable()) {
            throw ValidationException::withMessages(['ai' => 'Claude is not connected or its monthly budget is used up. You can still write this by hand.']);
        }
    }

    private function queue(array $attributes): ContentGeneration
    {
        // A lost run must not block the next one for ever.
        $open = ContentGeneration::query()->where('client_id', $attributes['client_id'])->where('article_id', $attributes['article_id'] ?? null)->where('kind', $attributes['kind'])->whereIn('status', ['queued', 'running']);
        (clone $open)->where('updated_at', '<', now()->subMinutes(self::LOST_AFTER_MINUTES))->update(['status' => 'failed', 'message' => 'This took too long and was stopped.', 'finished_at' => now()]);
        if ($running = $open->first()) {
            return $running;
        }
        try {
            $generation = DB::transaction(fn () => ContentGeneration::query()->create(['status' => 'queued', ...$attributes]));
        } catch (UniqueConstraintViolationException) {
            return $open->firstOrFail();
        }
        GenerateContent::dispatch($generation->workspace_id, $generation->id);

        return $generation->refresh();
    }
}
