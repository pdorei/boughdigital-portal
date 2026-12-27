<?php

namespace Tests\Feature\Portal2027;

use App\Models\ClientCommercial;
use App\Models\ClientDocument;
use App\Models\ClientRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Reports and the technical SEO audit: built from recorded figures, saved, and shown to the client only after release. */
class ReportBuilderFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-20 10:00:00');
        $this->setUpPortal();
        Storage::fake('local');
    }

    private function report(string $rest = '', ?int $client = null): string
    {
        return $this->url('reporting/clients/'.($client ?? $this->account->id)."/report$rest");
    }

    private function input(array $more = []): array
    {
        return ['type' => 'performance', 'sections' => ['traffic', 'keywords', 'movers', 'content', 'planned'], 'from' => '2026-10-01', 'to' => '2026-10-31', ...$more];
    }

    /** @return array<string, list<array>> the blocks under each main heading */
    private function sections(array $blocks): array
    {
        $found = [];
        $current = '';
        foreach ($blocks as $block) {
            $block['type'] === 'heading' && $block['level'] === 2 ? $current = $block['text'] : $found[$current][] = $block;
        }

        return $found;
    }

    private function keyword(string $keyword, int $volume, array $positions): void
    {
        $row = $this->account->trackedKeywords()->create(['workspace_id' => $this->space->id, 'keyword' => $keyword, 'volume' => $volume, 'is_tracked' => true]);
        foreach ($positions as $date => $position) {
            $row->positions()->create(['workspace_id' => $this->space->id, 'date' => $date, 'position' => $position, 'source' => 'import']);
        }
    }

    private function crawl(string $csv, string $date): int
    {
        return $this->as('team_leader')->post($this->url("reporting/clients/{$this->account->id}/crawls"), ['file' => UploadedFile::fake()->createWithContent('internal_all.csv', $csv), 'crawled_on' => $date], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    public function test_a_report_shows_only_what_was_recorded_in_the_period(): void
    {
        $this->keyword('family lawyer', 900, ['2026-09-20' => 12, '2026-10-30' => 5, '2026-11-15' => 1]);
        $this->keyword('will lawyer', 300, ['2026-10-02' => 8, '2026-10-29' => 14]);
        $this->keyword('not measured then', 100, ['2026-11-10' => 3]);
        foreach (['2026-09-15' => 40, '2026-10-05' => 60, '2026-10-20' => 30, '2026-11-02' => 500] as $date => $value) {
            $this->account->metrics()->create(['workspace_id' => $this->space->id, 'date' => $date, 'source' => 'import', 'metric' => 'visits', 'value' => $value]);
        }
        $this->piece(['title' => 'Published in October', 'stage' => 'published', 'published_at' => '2026-10-31 12:00:00']);
        $this->piece(['title' => 'Published in November', 'stage' => 'published', 'published_at' => '2026-11-03 12:00:00']);

        $data = $this->as('team_leader')->postJson($this->report('/preview'), $this->input())->assertOk()->json('data');
        $sections = $this->sections($data['blocks']);
        $this->assertSame([['Figure', 'This period', 'Period before'], ['Visits', '90', '40']], $sections['Visits and enquiries'][0]['rows']);
        $this->assertSame([['Keyword', 'Searches a month', 'Start', 'End'], ['family lawyer', '900', '12', '5'], ['will lawyer', '300', '8', '14']], $sections['Keyword positions'][2]['rows']);
        $this->assertSame(['family lawyer', '12', '5', '+7'], $sections['Biggest changes'][1]['rows'][1]);
        $this->assertStringContainsString('Published in October', json_encode($sections['Published content']));
        $this->assertStringNotContainsString('Published in November', json_encode($data));
        // Nothing is planned, and the report says so instead of leaving a gap.
        $this->assertSame(['Coming up'], $data['empty']);
        $this->assertSame('There are no figures for this section yet.', $sections['Coming up'][0]['text']);
        $this->assertSame(0, ClientDocument::query()->count());
    }

    public function test_it_is_saved_as_word_or_pdf_without_prices_and_waits_for_the_team_leader(): void
    {
        ClientCommercial::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 7654, 'piece_price' => 4321, 'margin_percent' => 37]);
        $this->piece(['title' => 'Published piece', 'stage' => 'published', 'published_at' => '2026-10-10', 'writer_rate' => 0.77]);
        $id = $this->as('admin')->postJson($this->report(), $this->input(['format' => 'word', 'share' => true, 'summary' => "A good month.\n- One\n- Two", 'sections' => ['summary', 'content']]))->assertCreated()->assertJsonPath('data.release_waiting', true)->json('data.id');
        $document = ClientDocument::query()->findOrFail($id);
        $this->assertSame([false, 'reports', $this->account->id], [$document->visible_to_client, $document->folder->value, $document->client_id]);
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($document->storage_path));
        $text = strip_tags($zip->getFromName('word/document.xml'));
        $this->assertStringContainsString('Published piece', $text);
        $this->assertStringContainsString('A good month.', $text);
        foreach (['7654', '7,654', '4321', '4,321', '0.77'] as $price) {
            $this->assertStringNotContainsString($price, $text);
        }

        // The client sees it only once their own Team Leader released it.
        $this->as('client')->getJson($this->url('portal/reports'))->assertOk()->assertJsonCount(0, 'data');
        $release = ClientRelease::query()->sole();
        $this->as('admin')->postJson($this->url("releases/$release->id/decision"), ['approve' => true])->assertForbidden();
        $this->as('team_leader')->postJson($this->url("releases/$release->id/decision"), ['approve' => true])->assertOk();
        $this->as('client')->getJson($this->url('portal/reports'))->assertOk()->assertJsonCount(1, 'data');

        $pdf = $this->as('team_leader')->postJson($this->report(), $this->input(['format' => 'pdf']))->assertCreated()->assertJsonPath('data.release_waiting', false)->json('data.id');
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get(ClientDocument::query()->findOrFail($pdf)->storage_path));
        $this->assertSame(1, ClientRelease::query()->count());
    }

    public function test_the_technical_audit_comes_from_the_crawl(): void
    {
        $audit = $this->input(['type' => 'audit', 'sections' => ['audit_overview', 'audit_issues', 'audit_changes', 'audit_competitors', 'audit_plan', 'audit_method']]);
        $this->as('team_leader')->postJson($this->report('/preview'), $audit)->assertUnprocessable()->assertJsonValidationErrors('crawl_id');
        $old = $this->crawl("Address,Status Code\nhttps://acorn.example/,200\nhttps://acorn.example/a,404\nhttps://acorn.example/b,404\n", '2026-09-01');
        $this->crawl("Address,Status Code\nhttps://acorn.example/,200\nhttps://acorn.example/a,404\n", '2026-11-01');
        $data = $this->postJson($this->report('/preview'), $audit)->assertOk()->json('data');
        $sections = $this->sections($data['blocks']);
        $text = json_encode($sections, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('https://acorn.example/a', $text);
        $this->assertStringNotContainsString('https://acorn.example/b', $text);
        $this->assertSame(['All addresses', '2'], $sections['Website overview'][0]['rows'][1]);
        $this->assertSame(['2', '1', '1', '0'], array_slice($sections['Changes since the last crawl'][1]['rows'][1], 1));
        // No column for titles in the file, so the audit says it was not checked. There is no competitor crawl either.
        $this->assertGreaterThan(5, count($sections['How we checked'][2]['items']));
        $this->assertSame(['Next to competitors'], $data['empty']);

        $this->assertStringContainsString('https://acorn.example/b', json_encode($this->postJson($this->report('/preview'), [...$audit, 'crawl_id' => $old])->assertOk()->json(), JSON_UNESCAPED_SLASHES));
        $id = $this->postJson($this->report(), [...$audit, 'format' => 'word'])->assertCreated()->json('data.id');
        $document = ClientDocument::query()->findOrFail($id);
        $this->assertSame(['technical', 'Technical SEO audit'], [$document->folder->value, DB::table('document_types')->where('id', $document->document_type_id)->value('name')]);
    }

    public function test_only_people_who_see_the_figures_build_reports(): void
    {
        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->as($role)->getJson($this->report())->assertNoAccess();
            $this->postJson($this->report('/preview'), $this->input())->assertNoAccess();
            $this->postJson($this->report(), $this->input(['format' => 'word']))->assertNoAccess();
        }
        $this->as('admin')->getJson($this->report())->assertOk()->assertJsonPath('data.can', ['save' => true, 'share' => true]);
        $this->postJson($this->report('/preview', $this->foreign->id), $this->input())->assertNotFound();
        $this->postJson($this->report('/preview'), $this->input(['from' => '2024-01-01']))->assertUnprocessable();
        $this->postJson($this->report('/preview'), $this->input(['sections' => ['prices']]))->assertUnprocessable();
        $this->assertSame(0, ClientDocument::query()->count());
    }
}
