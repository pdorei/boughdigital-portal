<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Delivery\WriteStrategy;
use App\Models\ClientDocument;
use App\Models\ContentGeneration;
use App\Services\Ai\DefaultPrompts;
use App\Services\Clients\Strategy\StrategyWriter;
use App\Services\Web\PublicPage;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** The content strategy: our own prompt, recorded figures only, written in parts. */
class ContentStrategyFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->connectClaude();
        Storage::fake('local');
        Queue::fake([WriteStrategy::class]);
        $this->app->instance(PublicPage::class, new PublicPage(fn (string $host): array => str_ends_with($host, '.example') ? ['93.184.216.34'] : []));
        $this->account->update(['website_url' => 'https://www.acorn.example', 'background' => ['priorities' => 'More enquiries', 'history' => 'SECRET-HISTORY', 'usp' => 'Fixed fees']]);
    }

    private function claude(mixed $answers): void
    {
        Http::swap(new Factory);
        Http::fake(['www.acorn.example*' => Http::response('<title>Acorn Legal</title><p>We help families.</p>', 200, ['Content-Type' => 'text/html']), 'api.anthropic.com/*' => $answers]);
    }

    private function type(): int
    {
        return collect($this->as('team_leader')->getJson($this->url("clients/{$this->account->id}/profile/checklist"))->assertOk()->json('data'))->firstWhere('name', 'Content strategy')['id'];
    }

    private function start(int $type): int
    {
        return $this->postJson($this->url("clients/{$this->account->id}/profile/checklist/$type/draft"))->assertOk()->json('data.generation.id');
    }

    private function runPart(int $id, int $part): void
    {
        DatabaseContext::forWorkspace($this->space, fn () => (new WriteStrategy($this->space->id, $id, $part))->handle(app(StrategyWriter::class)));
    }

    public function test_the_official_prompt_is_used_word_for_word(): void
    {
        $official = trim(file_get_contents(resource_path('prompts/content-strategy.md')));
        $this->assertStringStartsWith('I am a content strategist working for <clientname>, and I am looking to create a comprehensive content strategy', $official);
        $this->assertStringContainsString($official, DefaultPrompts::all()[StrategyWriter::PROMPT]['system']);
    }

    public function test_it_is_written_in_parts_from_recorded_figures_and_saved_after_a_check(): void
    {
        $row = ['workspace_id' => $this->space->id, 'is_tracked' => true];
        $one = $this->account->trackedKeywords()->create([...$row, 'keyword' => 'family lawyer', 'volume' => 900, 'intent' => 'commercial', 'url' => 'https://www.acorn.example/services/family', 'competitor_positions' => ['rival.example' => 3, 'other.example' => 25]]);
        $one->positions()->create(['workspace_id' => $this->space->id, 'date' => now()->toDateString(), 'position' => 7, 'source' => 'import']);
        $this->account->trackedKeywords()->create([...$row, 'keyword' => 'divorce costs', 'volume' => 700, 'competitor_positions' => ['rival.example' => 2, 'other.example' => 9]]);

        $type = $this->type();
        $id = $this->start($type);
        $this->postJson($this->url("clients/{$this->account->id}/profile/checklist/$type/draft"))->assertUnprocessable();
        $this->claude(Http::sequence(array_map(fn (string $part) => Http::response($this->claudeResponse("## Section $part\n\nText.")), StrategyWriter::PARTS)));
        foreach (array_keys(StrategyWriter::PARTS) as $part) {
            $this->runPart($id, $part);
            // A job that is delivered twice writes nothing.
            $this->runPart($id, $part);
        }
        Http::assertSentCount(1 + count(StrategyWriter::PARTS));
        $sent = Http::recorded(fn (Request $request) => str_contains($request->url(), 'anthropic'))->map(fn (array $pair) => json_encode($pair[0]->data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $first = $sent->first();
        foreach (['6 to 10 | 1 | 1 | 0', '| 2 | 1 | 700 |', '| /services/ | 1 | 1 | 900 |', 'More enquiries', 'Fixed fees', 'We help families', 'no Semrush domain figures were read yet'] as $text) {
            $this->assertTrue(str_contains($first, $text), "Missing: $text in ".mb_substr($first, -3500));
        }
        $this->assertStringNotContainsString('SECRET-HISTORY', $sent->implode(''));
        $this->assertStringContainsString('## Section 2 and 3', $sent->last());

        $strategy = $this->as('team_leader')->getJson($this->url("clients/{$this->account->id}/profile/checklist"))->assertOk()->assertJsonPath('strategy.status', 'done')->json('strategy');
        // The summary was written last and stands first; the tables follow so each figure can be checked.
        $this->assertStringStartsWith('## Section 1', $strategy['result']['text']);
        $this->assertStringContainsString("## Figures used\n", $strategy['result']['text']);
        $this->assertSame(0, ClientDocument::query()->count());

        $this->postJson($this->url("clients/{$this->account->id}/profile/checklist/$type/document"), ['title' => 'Strategy', 'text' => $strategy['result']['text']])->assertOk();
        $document = ClientDocument::query()->sole();
        $this->assertSame([$type, false], [$document->document_type_id, $document->visible_to_client]);
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($document->storage_path));
        $this->assertStringContainsString('<w:tbl>', $zip->getFromName('word/document.xml'));
    }

    public function test_a_stopped_run_continues_where_it_was(): void
    {
        $type = $this->type();
        $id = $this->start($type);
        $this->claude(Http::sequence([Http::response($this->claudeResponse('## 2. Overview')), Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'x']], 400)]));
        $this->runPart($id, 0);
        $this->runPart($id, 1);
        $this->assertSame('failed', ContentGeneration::query()->findOrFail($id)->status);
        $next = $this->start($type);
        $this->assertCount(1, ContentGeneration::query()->findOrFail($next)->result['parts']);
        Queue::assertPushed(WriteStrategy::class, fn (WriteStrategy $job) => $job->generationId === $next && $job->part === 1);
    }

    public function test_others_neither_start_nor_read_it(): void
    {
        $type = $this->type();
        $this->start($type);
        $draft = $this->url("clients/{$this->account->id}/profile/checklist/$type/draft");
        foreach (['writer', 'client', 'sales'] as $role) {
            $this->as($role)->postJson($draft)->assertNoAccess();
        }
        $this->as('writer')->getJson($this->url("clients/{$this->account->id}/profile/checklist"))->assertJsonPath('strategy', null);
        $this->as('admin')->postJson($this->url("clients/{$this->foreign->id}/profile/checklist/$type/draft"))->assertNotFound();
    }
}
