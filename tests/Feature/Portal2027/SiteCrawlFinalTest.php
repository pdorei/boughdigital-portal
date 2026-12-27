<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Reporting\ReadSiteCrawl;
use App\Models\CrawlPage;
use App\Models\SiteCrawl;
use App\Models\Task;
use App\Services\Audits\CrawlReader;
use App\Services\Audits\SiteCrawlService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** A Screaming Frog export: read, checked, compared and turned into tasks. */
class SiteCrawlFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const HEADER = '"Address","Content Type","Status Code","Indexability","Title 1","Meta Description 1","H1-1","H1-2","Word Count","Crawl Depth","Inlinks","Response Time","Hash","Size (bytes)"';

    private const GOOD = 'A useful title of a normal length';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Storage::fake('local');
    }

    /** @param array<string, string|int> $more */
    private function line(string $path, array $more = []): string
    {
        $row = [...['url' => "https://acorn.example$path", 'type' => 'text/html; charset=UTF-8', 'status' => 200, 'index' => 'Indexable', 'title' => self::GOOD." $path", 'description' => "What $path is about.", 'h1' => 'Heading', 'h2' => '', 'words' => 800, 'depth' => 1, 'inlinks' => 4, 'time' => '0.2', 'hash' => md5($path), 'size' => 9000], ...$more];

        return '"'.implode('","', array_map(fn ($cell) => str_replace('"', '""', (string) $cell), $row)).'"';
    }

    private function crawls(string $rest = '', ?int $client = null): string
    {
        return $this->url('reporting/clients/'.($client ?? $this->account->id)."/crawls$rest");
    }

    private function upload(string $csv, array $more = [], string $role = 'team_leader', string $name = 'internal_all.csv'): TestResponse
    {
        return $this->as($role)->post($this->crawls(), ['file' => UploadedFile::fake()->createWithContent($name, $csv), 'crawled_on' => '2026-11-01', ...$more], ['Accept' => 'application/json']);
    }

    private function counts(int $id): array
    {
        return array_filter(array_column($this->getJson($this->crawls("/$id"))->assertOk()->json('data.issues'), 'count', 'key'));
    }

    public function test_an_export_is_read_and_checked_with_the_fixed_rules(): void
    {
        $csv = "\xEF\xBB\xBF".implode("\n", [
            self::HEADER, $this->line('/'), $this->line('/gone', ['status' => 404, 'title' => '']), $this->line('/broken', ['status' => 503]), $this->line('/old', ['status' => 301]), $this->line('/silent', ['status' => 0]),
            $this->line('/hidden', ['index' => 'Non-Indexable', 'title' => '']), $this->line('/empty', ['title' => '', 'description' => '', 'h1' => '', 'words' => 299]), $this->line('/long', ['title' => str_repeat('a', 61), 'description' => str_repeat('b', 161), 'h2' => 'Second']),
            $this->line('/twin-1', ['title' => 'The same title on two of the pages', 'description' => 'Twin', 'hash' => 'same']), $this->line('/twin-2', ['title' => 'the same title on two of the pages ', 'description' => 'Twin', 'hash' => 'same']),
            $this->line('/far', ['depth' => 4, 'inlinks' => 0, 'time' => '1.5', 'title' => 'Short']), $this->line('/photo.jpg', ['type' => 'image/jpeg', 'size' => 300000, 'title' => '']),
            $this->line('/', ['url' => 'http://acorn.example/']), '"not an address"', $this->line('/long', ['title' => 'Twice in the file']),
        ]);
        $id = $this->upload($csv)->assertCreated()->json('data.id');
        $crawl = SiteCrawl::query()->findOrFail($id);
        $this->assertSame(['done', 13, 'acorn.example', null], [$crawl->status, $crawl->pages, $crawl->site, $crawl->storage_path]);
        // The upload is gone once it was read.
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertEquals([
            'not_found' => 1, 'server_error' => 1, 'redirect' => 1, 'no_response' => 1, 'not_indexable' => 1, 'title_missing' => 1, 'description_missing' => 1, 'h1_missing' => 1, 'thin' => 1, 'title_long' => 1, 'description_long' => 1, 'h1_multiple' => 1,
            'title_duplicate' => 4, 'description_duplicate' => 4, 'content_duplicate' => 4, 'deep' => 1, 'orphan' => 1, 'slow' => 1, 'title_short' => 1, 'large_image' => 1, 'insecure' => 1,
        ], $this->counts($id));
        $this->getJson($this->crawls("/$id/pages?issue=not_found"))->assertOk()->assertJsonPath('data.0.url', 'https://acorn.example/gone')->assertJsonPath('meta.total', 1);
        $this->getJson($this->crawls("/$id/pages?issue=made_up"))->assertUnprocessable();
        $this->getJson($this->crawls("/$id"))->assertJsonPath('data.previous', null)->assertJsonPath('data.totals.statuses.4xx', 1);
    }

    public function test_a_rule_without_its_column_is_not_checked(): void
    {
        $id = $this->upload("Address;Status Code\nhttps://acorn.example/;200\nhttps://acorn.example/x;404\n")->assertCreated()->json('data.id');
        $issues = collect($this->getJson($this->crawls("/$id"))->assertOk()->json('data.issues'))->pluck('count', 'key');
        $this->assertSame([1, 0, null, null, null], [$issues['not_found'], $issues['redirect'], $issues['title_missing'], $issues['thin'], $issues['not_indexable']]);
    }

    public function test_files_that_are_no_crawl_are_refused_and_leave_nothing(): void
    {
        foreach (["Name,Phone\nKim,1\n", self::HEADER."\n", "\xFF\xFEA\0d\0"] as $text) {
            $id = $this->upload($text)->assertCreated()->json('data.id');
            $crawl = SiteCrawl::query()->findOrFail($id);
            $this->assertSame('failed', $crawl->status);
            $this->assertNotEmpty($crawl->message);
        }
        $this->assertSame([0, []], [CrawlPage::query()->count(), Storage::disk('local')->allFiles()]);
        $this->upload('x', name: 'crawl.exe')->assertUnprocessable();
        $this->as('team_leader')->post($this->crawls(), ['file' => UploadedFile::fake()->create('big.csv', CrawlReader::MAX_KILOBYTES + 1, 'text/csv'), 'crawled_on' => '2026-11-01'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "Address,Status Code\n");
        for ($i = 0; $i <= CrawlReader::MAX_ROWS; $i++) {
            fwrite($stream, "https://a.example/$i,200\n");
        }
        rewind($stream);
        $before = memory_get_usage();
        try {
            foreach ((new CrawlReader)->rows($stream) as $row) {
                // Reading line by line keeps nothing.
            }
            $this->fail('Too many rows were accepted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('50,000', $exception->getMessage());
        }
        $this->assertLessThan(2_000_000, memory_get_usage() - $before);
    }

    public function test_a_crawl_is_compared_with_the_one_before_and_with_a_competitor(): void
    {
        $rival = $this->account->competitors()->create(['workspace_id' => $this->space->id, 'competitor_name' => 'Rival', 'competitor_domain' => 'rival.example']);
        $this->upload(implode("\n", [self::HEADER, $this->line('/a', ['title' => '']), $this->line('/b', ['title' => '']), $this->line('/c')]), ['crawled_on' => '2026-10-01']);
        $this->upload(implode("\n", [self::HEADER, $this->line('/a'), $this->line('/b', ['words' => 10])]), ['competitor_id' => $rival->id])->assertCreated()->assertJsonPath('data.competitor', 'Rival');
        $id = $this->upload(implode("\n", [self::HEADER, $this->line('/a'), $this->line('/b', ['title' => '']), $this->line('/new', ['title' => '']), $this->line('/new-2')]))->assertCreated()->json('data.id');
        $data = $this->getJson($this->crawls("/$id"))->assertOk()->assertJsonPath('data.previous.crawled_on', '2026-10-01')->assertJsonPath('data.previous.new_pages', 2)->assertJsonPath('data.previous.gone_pages', 1)->json('data');
        $title = collect($data['issues'])->firstWhere('key', 'title_missing');
        $this->assertSame([2, 2, 1, 1], [$title['count'], $title['before'], $title['fixed'], $title['added']]);
        $this->assertSame('Rival', $data['competitors'][0]['competitor']);
        $shares = collect($data['competitors'][0]['shares'])->keyBy('key');
        $this->assertEquals([50, 0], [$shares['title_missing']['ours'], $shares['title_missing']['theirs']]);
        $this->assertEquals([0, 50], [$shares['thin']['ours'], $shares['thin']['theirs']]);
        $foreign = $this->foreign->competitors()->create(['workspace_id' => $this->other->id, 'competitor_name' => 'Elsewhere', 'competitor_domain' => 'e.example']);
        $this->upload('x', ['competitor_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('competitor_id');
    }

    public function test_chosen_issues_become_tasks_once(): void
    {
        $id = $this->upload(implode("\n", [self::HEADER, $this->line('/a', ['status' => 404]), $this->line('/b', ['words' => 10])]))->json('data.id');
        $make = fn (array $issues) => $this->postJson($this->crawls("/$id/tasks"), ['issues' => $issues, 'due_date' => '2027-02-01', 'assigned_to' => $this->people['va']->id]);
        $make(['not_found', 'thin'])->assertCreated()->assertJsonPath('data.created', 2);
        $task = Task::query()->where('priority', 'high')->sole();
        $this->assertSame([$this->account->id, 'Audit fix', $this->people['va']->id, false], [$task->client_id, $task->task_type, $task->assigned_to, (bool) $task->visible_to_client]);
        $this->assertStringContainsString('https://acorn.example/a', $task->description);
        $make(['thin'])->assertUnprocessable();
        $make(['redirect'])->assertUnprocessable();
        $this->assertSame(2, Task::query()->count());
    }

    public function test_crawls_are_for_the_people_who_run_the_account(): void
    {
        $id = $this->upload(self::HEADER."\n".$this->line('/a'))->json('data.id');
        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->assertContains($this->as($role)->getJson($this->crawls())->status(), [403, 404], $role);
            $this->assertContains($this->getJson($this->crawls("/$id"))->status(), [403, 404], $role);
            $this->assertContains($this->upload('x', role: $role)->status(), [403, 404], $role);
            $this->assertContains($this->postJson($this->crawls("/$id/tasks"), ['issues' => ['thin']])->status(), [403, 404], $role);
            $this->assertContains($this->deleteJson($this->crawls("/$id"))->status(), [403, 404], $role);
        }
        $this->as('admin')->getJson($this->crawls('', $this->foreign->id))->assertNotFound();
        $birch = $this->client($this->space, 'birch');
        $this->as('admin')->getJson($this->crawls("/$id", $birch->id))->assertNotFound();
        $this->as('team_leader')->getJson($this->crawls('', $birch->id))->assertNoAccess();
        $this->as('admin')->deleteJson($this->crawls("/$id"))->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, CrawlPage::query()->count());
    }

    public function test_a_job_that_runs_twice_or_dies_leaves_one_clear_result(): void
    {
        Queue::fake();
        $id = $this->upload(self::HEADER."\n".$this->line('/a'))->assertJsonPath('data.status', 'queued')->json('data.id');
        Queue::assertPushedOn('reports', ReadSiteCrawl::class);
        DatabaseContext::forWorkspace($this->space->id, function () use ($id) {
            app(SiteCrawlService::class)->run($id);
            app(SiteCrawlService::class)->run($id);
        });
        $this->assertSame(1, CrawlPage::query()->count());
        $second = $this->upload(self::HEADER."\n".$this->line('/a'))->json('data.id');
        DatabaseContext::forWorkspace($this->space->id, fn () => (new ReadSiteCrawl($this->space->id, $second))->failed(null));
        $this->assertSame('failed', SiteCrawl::query()->findOrFail($second)->status);
    }
}
