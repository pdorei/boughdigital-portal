<?php

namespace App\Services\Clients;

use App\Enums\DocumentFolder;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Clients\Strategy\StrategyWriter;
use App\Services\Documents\DocumentService;
use App\Services\Semrush\SemrushData;
use App\Services\Web\PageUnavailable;
use App\Services\Web\WebsiteReader;
use App\Support\DocumentBlocks;
use Illuminate\Validation\ValidationException;

/**
 * Writes a first version of a document on the checklist from what the portal
 * knows and the client's home page. Nothing is kept until a person has read it
 * and saved it, and the client does not see it until someone shares it.
 */
class DocumentDraftService
{
    /** Prompts a document type can use, and the standard types that start with another one than the first. */
    public const PROMPTS = ['documents.draft', 'documents.voice', 'documents.strategy', StrategyWriter::PROMPT, self::OWN];

    /** Uses the instructions written for this one type. */
    public const OWN = 'documents.own';

    private const DEFAULTS = ['Brand guidelines' => 'documents.voice', 'Tone of voice' => 'documents.voice', 'Style guide' => 'documents.voice', 'Content strategy' => StrategyWriter::PROMPT, 'Keyword report' => 'documents.strategy', 'Competitor list' => 'documents.strategy'];

    public function __construct(private AiService $ai, private WebsiteReader $websites, private DocumentService $documents, private StrategyWriter $strategies) {}

    public static function promptKey(DocumentType $type): string
    {
        return $type->prompt?->key ?? self::DEFAULTS[$type->name] ?? self::PROMPTS[0];
    }

    /** @return list<array{value: string, label: string}> */
    public function prompts(): array
    {
        return array_map(function (string $key): array {
            $prompt = $this->ai->find($key);

            return ['value' => $prompt->key, 'label' => $prompt->name];
        }, self::PROMPTS);
    }

    public function choosePrompt(DocumentType $type, User $user, string $key, ?string $instructions = null): void
    {
        abort_unless($user->roleInWorkspace($type->workspace_id)?->canManageWorkspace(), 403);
        if ($key === self::OWN && blank($instructions)) {
            throw ValidationException::withMessages(['instructions' => 'Write what this document should contain.']);
        }
        // Kept when a shared prompt is chosen, so they can be used again.
        $type->update(['prompt_id' => $this->ai->find($key)->id, ...filled($instructions) ? ['instructions' => $instructions] : []]);
    }

    /** @return array{text: string, notes: list<string>}|array{generation: array<string, mixed>} */
    public function draft(Client $client, User $user, DocumentType $type): array
    {
        abort_unless($user->can('create', [ClientDocument::class, $client]), 403);
        if ($type->name === ImmersionService::DOCUMENT) {
            throw ValidationException::withMessages(['type' => 'This document is made from the answers under Profile.']);
        }
        if (self::promptKey($type) === StrategyWriter::PROMPT) {
            return ['generation' => $this->strategies->request($client, $user)->only(['id', 'kind', 'status'])];
        }
        if (! $this->ai->isAvailable()) {
            throw ValidationException::withMessages(['ai' => 'Claude is not connected or its monthly budget is used up.']);
        }
        $notes = [];
        $site = null;
        try {
            $site = $client->website_url ? $this->websites->read($client->website_url) : null;
            $notes[] = $site ? "The home page {$site['url']} was read." : 'No website is recorded, so none was read.';
        } catch (PageUnavailable $exception) {
            $notes[] = "The website was not read: {$exception->getMessage()}";
        }
        $keywords = SemrushData::forAi($client->trackedKeywords()->orderByRaw('volume desc nulls last')->get())->sortByDesc('volume')->take(40)->pluck('keyword');
        if ($keywords->isEmpty()) {
            $notes[] = $client->trackedKeywords()->exists() ? 'The keywords came from Semrush, and Claude may not read those. Follow the ones that matter.' : 'No keywords are imported yet.';
        }
        try {
            $text = $this->ai->text(self::promptKey($type), [
                'document' => $type->name, 'instructions' => $type->instructions, 'client' => $client->name, 'industry' => $client->industry, 'country' => $client->country, 'guidelines' => app(ClientAiConfigService::class)->asText($client), 'website' => $site ? implode("\n", array_filter([$site['title'], $site['description'], $site['text']])) : null,
                'keywords' => $keywords->implode(', ') ?: null, 'competitors' => $client->competitors()->pluck('competitor_name')->implode(', ') ?: null, 'topics' => $client->contentPillars()->pluck('name')->implode(', ') ?: null,
            ], $client->workspace_id, $client, $user, maxTokens: 6000);
        } catch (ClaudeException $exception) {
            throw ValidationException::withMessages(['ai' => $exception->getMessage()]);
        }

        return ['text' => $text, 'notes' => $notes];
    }

    /** Keeps the checked text as a Word file of the client. */
    public function save(Client $client, User $user, DocumentType $type, string $title, string $text): ClientDocument
    {
        return $this->documents->make($client, $user, (new DocumentBlocks)->marked($text), $title, 'word', DocumentFolder::Other, $type);
    }
}
