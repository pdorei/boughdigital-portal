<?php

namespace App\Services\People;

use App\Models\NewsItem;
use App\Models\UpdateSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Web\FeedReader;
use App\Services\Web\PageUnavailable;
use Illuminate\Support\Str;

/**
 * Adds new items from the news feeds of accepted sources. Claude summarises
 * them; without Claude the feed's own text is shown and marked as such.
 */
class UpdatePuller
{
    private const PER_SOURCE = 10;

    private const MAX_AGE_DAYS = 30;

    private const FIRST_UNDATED = 3;

    public function __construct(private FeedReader $feeds, private AiService $ai) {}

    /** @return int how many updates were added */
    public function pull(Workspace $workspace, ?string $job = null): int
    {
        return UpdateSource::query()->whereBelongsTo($workspace)->whereNull('removed_at')->orderBy('id')->get()->sum(function (UpdateSource $source) use ($workspace, $job): int {
            try {
                if ($source->type === 'linkedin') {
                    throw new PageUnavailable('LinkedIn offers no news feed. Add its updates by hand.');
                }
                $added = $this->add($workspace, $source, $this->feeds->read($source->url), $job);
                $source->update(['checked_at' => now(), 'last_error' => null]);

                return $added;
            } catch (PageUnavailable $exception) {
                $source->update(['checked_at' => now(), 'last_error' => mb_substr($exception->getMessage(), 0, 300)]);

                return 0;
            }
        });
    }

    private function add(Workspace $workspace, UpdateSource $source, array $items, ?string $job): int
    {
        $host = LearningService::host($source->url);
        // Only pages of the accepted site itself, not what its feed may link to elsewhere.
        $items = collect($items)->filter(fn (array $item) => LearningService::host($item['url']) === $host && (! $item['at'] || $item['at']->gte(now()->subDays(self::MAX_AGE_DAYS))))
            ->unique('url')->sortByDesc(fn (array $item) => $item['at']?->getTimestamp() ?? 0);
        // A list of headlines has no dates. The first time only the top ones count as new; after that, what was not there before.
        $undated = $items->whereNull('at')->pluck('url');
        if ($undated->isNotEmpty()) {
            $seen = $source->seen_urls;
            $fresh = $seen === null ? $undated->take(self::FIRST_UNDATED) : $undated->diff($seen);
            $source->seen_urls = $undated->merge($seen ?? [])->unique()->take(200)->values()->all();
            $items = $items->filter(fn (array $item) => $item['at'] || $fresh->contains($item['url']));
        }
        $known = NewsItem::query()->whereBelongsTo($workspace)->whereIn('url', $items->pluck('url'))->pluck('url')->flip();
        $new = $items->reject(fn (array $item) => $known->has($item['url']))->take(self::PER_SOURCE)->values();
        if ($new->isEmpty()) {
            return 0;
        }
        $written = $this->summaries($workspace, $new->all(), $job);

        return $new->filter(function (array $item, int $index) use ($workspace, $source, $written): bool {
            $summary = trim((string) ($written[$index]['summary'] ?? ''));

            return NewsItem::query()->createOrFirst(['workspace_id' => $workspace->id, 'url' => $item['url']], [
                'update_source_id' => $source->id, 'title' => $item['title'], 'summary' => mb_substr($summary, 0, 1000) ?: (Str::limit($item['text'], 300) ?: null), 'summary_by' => $summary !== '' ? 'claude' : 'source',
                'tags' => self::tags($written[$index]['tags'] ?? []), 'published_at' => $item['at'] ?? now(),
            ])->wasRecentlyCreated;
        })->count();
    }

    /** @return ?array{summary: string, tags: list<string>} null without Claude */
    public function summarise(Workspace $workspace, User $user, string $title, string $text): ?array
    {
        $written = $this->summaries($workspace, [['title' => $title, 'text' => $text]], null, $user)[0] ?? null;

        return filled($written['summary'] ?? null) ? ['summary' => mb_substr(trim((string) $written['summary']), 0, 1000), 'tags' => self::tags($written['tags'] ?? [])] : null;
    }

    private static function tags(array $tags): array
    {
        return collect($tags)->map(fn ($tag) => mb_strtolower(mb_substr(Str::squish((string) $tag), 0, 40)))->filter()->unique()->take(4)->values()->all();
    }

    /** @return array<int, array{summary: string, tags: list<string>}> by position */
    private function summaries(Workspace $workspace, array $items, ?string $job, ?User $user = null): array
    {
        if (! $this->ai->isAvailable()) {
            return [];
        }
        $text = implode("\n\n", array_map(fn (array $item, int $index) => "Item $index: {$item['title']}\n{$item['text']}", $items, array_keys($items)));
        try {
            $answer = $this->ai->json('people.updates', ['items' => $text], [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['items'],
                'properties' => ['items' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['item', 'summary', 'tags'],
                    'properties' => ['item' => ['type' => 'integer'], 'summary' => ['type' => 'string'], 'tags' => ['type' => 'array', 'items' => ['type' => 'string']]],
                ]]],
            ], $workspace->id, user: $user, job: $job, maxTokens: 2500);
        } catch (ClaudeException) {
            return [];
        }

        return collect($answer['items'] ?? [])->filter(fn ($row) => is_array($row) && isset($row['item']))->keyBy('item')->all();
    }
}
