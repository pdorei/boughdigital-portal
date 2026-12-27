<?php

namespace App\Jobs\Delivery;

use App\Contracts\RunsInWorkspace;
use App\Enums\DeliveryScoreCategory;
use App\Models\Article;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Clients\ClientAiConfigService;
use App\Services\Content\ContentTypeService;
use App\Services\Delivery\DeliveryWorkflowService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Throwable;

/** Gives a submitted piece its first score, then hands it to the Team Leader. */
class ScoreArticle implements RunsInWorkspace, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 290;

    public int $tries = 1;

    /** A second request while this one waits or runs is ignored. */
    public int $uniqueFor = 600;

    public function __construct(public int $workspaceId, public int $articleId, public int $revision, public bool $again = false)
    {
        $this->onQueue('ai');
        $this->afterCommit();
    }

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public function uniqueId(): string
    {
        return "$this->articleId:$this->revision";
    }

    public function handle(AiService $ai, DeliveryWorkflowService $workflow, ContentTypeService $types, ClientAiConfigService $settings): void
    {
        $article = Article::query()->with(['client.aiConfig', 'writer:id,name'])->find($this->articleId);
        if (! $article) {
            return;
        }

        if (! $ai->isAvailable()) {
            $this->finish($workflow, $article, null, 'Claude is not connected.');

            return;
        }

        try {
            $scores = array_column(DeliveryScoreCategory::cases(), 'value');
            $text = ['type' => 'string'];
            $list = ['type' => 'array', 'items' => $text];
            $type = collect($types->all($article->workspace_id))->firstWhere('value', $article->content_type?->value);
            $result = $ai->json('delivery.score', [
                'title' => $article->title, 'writer' => $article->writer?->name, 'client' => $article->client->name, 'type' => $type['label'] ?? null, 'process' => implode("\n", array_filter([$type['quality_check'] ?? null, ContentTypeService::rulesOf($article)['quality_prompt']])) ?: null, 'guidelines' => $settings->asText($article->client),
                'brief' => json_encode($article->brief, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'keywords' => implode(', ', array_filter([$article->primary_keyword, ...($article->secondary_keywords ?? [])])),
                'word_target' => $article->word_target, 'word_count' => $article->word_count, 'due' => $article->due_date?->toDateString(), 'submitted' => $article->submitted_at?->toDateString(), 'body' => $article->content_body,
            ], [
                'type' => 'object', 'additionalProperties' => false, 'required' => [...$scores, 'justifications', 'key_issues', 'updates', 'workload', 'went_well', 'improve', 'notes'],
                'properties' => [...array_fill_keys($scores, ['type' => 'integer']), 'justifications' => ['type' => 'object', 'additionalProperties' => false, 'required' => $scores, 'properties' => array_fill_keys($scores, $text)],
                    'key_issues' => $text, 'updates' => $list, 'workload' => $text, 'went_well' => $list, 'improve' => $list, 'notes' => $text],
            ], $article->workspace_id, $article->client, job: self::class, articleId: $article->id);
            $this->finish($workflow, $article, [
                'categories' => $result, 'notes' => self::feedback($result), 'prompt_version_id' => $ai->usedVersionId(),
                'details' => array_filter(Arr::only($result, ['justifications', 'key_issues', 'updates', 'workload'])),
            ]);
        } catch (ClaudeException $exception) {
            $this->finish($workflow, $article, null, $exception->getMessage());
        }
    }

    private function finish(DeliveryWorkflowService $workflow, Article $article, ?array $result, ?string $reason = null): void
    {
        if (! $this->again) {
            $workflow->finishAiCheck($article, $this->revision, $result, $reason);
        } elseif ($result) {
            $workflow->addAiScore($article, $this->revision, $result);
        }
    }

    /** The draft feedback for the writer, in the order of Bough's template. */
    private static function feedback(array $result): ?string
    {
        $list = fn (string $title, mixed $rows) => is_array($rows) && $rows ? "$title:\n".implode("\n", array_map(fn ($row) => '- '.trim((string) $row), $rows)) : null;
        $lists = array_filter([$list('What went well', $result['went_well'] ?? null), $list('Areas for improvement', $result['improve'] ?? null)]);
        $takeaway = trim((string) ($result['notes'] ?? ''));

        return implode("\n\n", [...$lists, ...$takeaway === '' ? [] : [($lists ? "Key takeaway:\n" : '').$takeaway]]) ?: null;
    }

    /** A crashed check must not leave the piece stuck between the writer and the Team Leader. */
    public function failed(?Throwable $exception): void
    {
        if (! $this->again && $article = Article::query()->find($this->articleId)) {
            app(DeliveryWorkflowService::class)->finishAiCheck($article, $this->revision, null, 'the check failed.');
        }
    }
}
