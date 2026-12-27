<?php

namespace App\Services\Clients\Strategy;

use App\Jobs\Delivery\WriteStrategy;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ContentGeneration;
use App\Models\User;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Clients\ClientAiConfigService;
use App\Services\Clients\ClientProfileService;
use App\Services\Web\PageUnavailable;
use App\Services\Web\WebsiteReader;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Writes the content strategy with our official prompt, a few sections at a
 * time because all ten do not fit in one answer. The summary comes last. The
 * result is a draft: a person checks it and saves it as a document.
 */
class StrategyWriter
{
    public const PROMPT = 'documents.content_strategy';

    /** Sections in the order they are written. */
    public const PARTS = ['2 and 3', '4', '5 and 6', '7 and 8', '9', '10', '1'];

    /** Of the internal notes only these are used. Past issues, working notes and names of people stay out. */
    private const NOTES = ['challenges', 'priorities'];

    public function __construct(private AiService $ai, private StrategyFigures $figures, private WebsiteReader $websites, private ClientAiConfigService $settings) {}

    public function request(Client $client, User $user): ContentGeneration
    {
        $this->authorize($client, $user);
        if (! $this->ai->isAvailable()) {
            throw ValidationException::withMessages(['ai' => 'Claude is not connected or its monthly budget is used up.']);
        }
        // Sections of a run that stopped less than a day ago are kept, so they are not paid for twice.
        $last = $this->latest($client);
        $kept = $last?->status === 'failed' && $last->created_at->gt(now()->subDay()) ? Arr::only($last->result ?? [], ['parts', 'figures', 'for_claude', 'missing', 'website', 'notes']) : [];
        try {
            return DB::transaction(function () use ($client, $user, $kept) {
                $generation = ContentGeneration::query()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'user_id' => $user->id, 'kind' => 'strategy', 'status' => 'queued', 'result' => $kept ?: null]);
                WriteStrategy::dispatch($client->workspace_id, $generation->id, count($kept['parts'] ?? []));

                return $generation;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['ai' => 'Claude is already writing the strategy of this client.']);
        }
    }

    public function latest(Client $client): ?ContentGeneration
    {
        return ContentGeneration::query()->where(['client_id' => $client->id, 'kind' => 'strategy'])->latest('id')->first();
    }

    /** One part per job. The part number makes a job that is delivered twice harmless. */
    public function write(int $id, int $part): void
    {
        // Claimed only by the job for the next part, so a late copy does not block it.
        if (! ContentGeneration::query()->whereKey($id)->where('status', 'queued')->whereRaw("coalesce(jsonb_array_length((result::jsonb)->'parts'), 0) = ?", [$part])->update(['status' => 'running', 'updated_at' => now()])) {
            return;
        }
        $generation = ContentGeneration::query()->with(['client.workspace', 'client.aiConfig', 'user'])->findOrFail($id);
        $state = $generation->result ?? [];
        $client = $generation->client;
        try {
            // Rights may have changed since the click.
            abort_unless($generation->user?->is_active, 403);
            $this->authorize($client, $generation->user);
            $state = $state ?: $this->collect($client);
            $sections = self::PARTS[$part];
            $text = trim($this->ai->text(self::PROMPT, [
                'sections' => $sections, 'client' => $client->name, 'industry' => $client->industry, 'country' => $client->country, 'address' => $client->website_url,
                'topics' => $client->contentPillars()->pluck('name')->implode(', ') ?: null, 'competitors' => $client->competitors()->pluck('competitor_name')->implode(', ') ?: null,
                'notes' => collect(self::NOTES)->filter(fn (string $key) => filled($client->background[$key] ?? null))->map(fn (string $key) => ClientProfileService::BACKGROUND[$key].":\n".$client->background[$key])->implode("\n\n") ?: null,
                'guidelines' => $this->settings->asText($client), 'website' => $state['website'], 'figures' => trim($state['for_claude']['figures']."\n\nMissing data:\n".implode("\n", $state['for_claude']['missing'])),
                'earlier' => mb_substr(implode("\n\n", $state['parts'] ?? []), 0, 60000) ?: null,
            ], $client->workspace_id, $client, $generation->user, WriteStrategy::class, 10000));
            if ($text === '') {
                throw ValidationException::withMessages(['ai' => "Claude returned nothing for section $sections. Try again."]);
            }
            $state['parts'] = [...$state['parts'] ?? [], $text];
            $done = count($state['parts']) === count(self::PARTS);
            DB::transaction(function () use ($generation, $state, $done, $part): void {
                $generation->update(['result' => $done ? [...$state, 'text' => $this->finish($state)] : $state, 'status' => $done ? 'done' : 'queued', 'message' => $done ? 'The content strategy is written. Check it before you save it.' : ($part + 1).' of '.count(self::PARTS).' parts are written.', 'prompt_version_id' => $this->ai->usedVersionId(), 'finished_at' => $done ? now() : null]);
                if (! $done) {
                    WriteStrategy::dispatch($generation->workspace_id, $generation->id, $part + 1);
                }
            });
        } catch (ClaudeException|ValidationException $exception) {
            $this->fail($id, $exception->getMessage());
        }
    }

    public function fail(int $id, string $message): void
    {
        ContentGeneration::query()->whereKey($id)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed', 'message' => Str::limit($message, 480), 'finished_at' => now(), 'updated_at' => now()]);
    }

    /** The summary goes first; the counted tables follow at the end, so every figure can be checked. */
    private function finish(array $state): string
    {
        $parts = $state['parts'];
        $summary = array_pop($parts);

        return implode("\n\n", array_filter([$summary, ...$parts, "## Figures used\n\nCounted by the portal from recorded data.", $state['figures'], $state['missing'] ? "### Data we do not have\n\n".implode("\n", array_map(fn (string $line) => "- $line", $state['missing'])) : null]));
    }

    private function collect(Client $client): array
    {
        [$tables, $missing] = $this->figures->build($client);
        // Claude gets no Semrush figures without the consent of Semrush. The tables at the end of the document have them.
        [$readable, $absent] = $this->figures->build($client, forAi: true);
        $site = null;
        $notes = [];
        try {
            $site = $client->website_url ? $this->websites->read($client->website_url) : null;
            $notes[] = $site ? "The home page {$site['url']} was read." : 'No website is recorded, so none was read.';
        } catch (PageUnavailable $exception) {
            $notes[] = "The website was not read: {$exception->getMessage()}";
        }

        return ['figures' => $tables->toText(), 'missing' => $missing, 'for_claude' => ['figures' => $readable->toText(), 'missing' => $absent], 'notes' => $notes, 'website' => $site ? mb_substr(implode("\n", array_filter([$site['title'], $site['description'], $site['text']])), 0, 8000) : null, 'parts' => []];
    }

    private function authorize(Client $client, User $user): void
    {
        abort_unless($user->can('create', [ClientDocument::class, $client]), 403);
    }
}
