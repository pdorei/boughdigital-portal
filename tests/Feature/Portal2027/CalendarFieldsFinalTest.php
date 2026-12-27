<?php

namespace Tests\Feature\Portal2027;

use App\Enums\PlatformIntegrationProvider;
use App\Models\ClientDocument;
use App\Models\PlatformIntegration;
use App\Support\ExcelFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;
use ZipArchive;

/** The planning fields of a calendar entry and the calendar as a spreadsheet. */
class CalendarFieldsFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const FIELDS = ['persona' => 'School leaver', 'funnel_stage' => 'awareness', 'business_goal' => 'More enquiries', 'search_volume' => 390, 'keyword_difficulty' => 24, 'word_target' => 1800, 'meta_title' => 'Choose a roof ladder', 'meta_description' => 'How to choose.', 'schema_markup' => 'FAQPage JSON-LD', 'faq' => 'Yes, 8 questions', 'internal_links' => '/admissions', 'optimisation_url' => 'https://app.surferseo.com/drafts/1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function calendar(string $rest = ''): string
    {
        return $this->url("clients/{$this->account->id}/content-calendar$rest");
    }

    public function test_the_planning_fields_are_saved_and_checked(): void
    {
        $id = $this->as('team_leader')->postJson($this->calendar(), ['title' => 'Roof ladders', ...self::FIELDS])->assertCreated()->assertJsonPath('data.persona', 'School leaver')->assertJsonPath('data.funnel_stage', 'awareness')->json('data.id');
        $this->getJson($this->calendar("/$id"))->assertOk()->assertJson(['data' => self::FIELDS]);
        $this->patchJson($this->calendar("/$id"), ['keyword_difficulty' => 101, 'funnel_stage' => 'later', 'optimisation_url' => 'javascript:alert(1)'])->assertUnprocessable()->assertJsonValidationErrors(['keyword_difficulty', 'funnel_stage', 'optimisation_url']);
        $this->patchJson($this->calendar("/$id"), ['persona' => null])->assertOk()->assertJsonPath('data.persona', null)->assertJsonPath('data.business_goal', 'More enquiries');
        $this->as('writer')->patchJson($this->calendar("/$id"), ['persona' => 'x'])->assertForbidden();
    }

    public function test_the_calendar_is_exported_in_the_three_layouts(): void
    {
        $this->account->trackedKeywords()->create(['workspace_id' => $this->space->id, 'keyword' => 'roof clips', 'volume' => 210, 'difficulty' => 2]);
        $this->as('admin')->postJson($this->calendar(), ['title' => '=HYPERLINK("http://bad.example")', 'target_keyword' => 'Roof clips', 'publish_date' => '2027-01-20', ...self::FIELDS, 'search_volume' => null, 'keyword_difficulty' => null])->assertCreated();
        $this->postJson($this->calendar(), ['title' => 'Later piece', 'publish_date' => '2027-05-01'])->assertCreated();
        $csv = fn (string $layout, string $more = '') => $this->get($this->calendar("-export?format=csv&layout=$layout$more"))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();

        $strategy = $csv('strategy');
        $this->assertStringContainsString('Status,Title,"Content Format","Content Pillar","Target Persona","Target Keywords"', $strategy);
        // The volume and difficulty of the keyword are used when the entry has none. A formula stays text.
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://bad.example\"\")\"", $strategy);
        $this->assertStringContainsString('"School leaver","Roof clips",210,2,"More enquiries",Awareness,20/01/2027', $strategy);
        $this->assertStringContainsString('Later piece', $strategy);
        $this->assertStringNotContainsString('Later piece', $csv('strategy', '&to=2027-02-01'));
        $this->assertStringContainsString('"Focus Keyword",MV,KD,"Related Keywords"', $csv('keywords'));
        $this->assertStringContainsString('"January 2027","Roof clips",210,2', $csv('keywords'));
        $this->assertStringContainsString('"Surfer/Semrush Link","Actual Word Count","Google Doc","Publish Date","Live url"', $csv('production'));

        $excel = $this->get($this->calendar('-export?format=xlsx&layout=strategy'))->assertOk()->getContent();
        file_put_contents($path = tempnam(sys_get_temp_dir(), 'x'), $excel);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertNotFalse(simplexml_load_string($sheet));
        $this->assertStringContainsString('=HYPERLINK(', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('<v>210</v>', $sheet);
        unlink($path);
        $this->get($this->calendar('-export?format=pdf&layout=strategy'), ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_only_people_with_the_calendar_of_this_client_can_export(): void
    {
        $url = $this->calendar('-export?format=csv&layout=strategy');
        $this->as('writer')->getJson($url)->assertOk();
        foreach (['sales', 'client'] as $role) {
            $this->assertContains($this->as($role)->getJson($url)->status(), [403, 404], $role);
        }
        $this->as('admin')->getJson($this->url("clients/{$this->foreign->id}/content-calendar-export?format=csv&layout=strategy"))->assertNotFound();
        $this->as('writer')->postJson($this->calendar('-export/google'), ['layout' => 'strategy'])->assertForbidden();
    }

    public function test_a_new_google_sheet_gets_the_rows_and_its_link_is_kept(): void
    {
        $this->as('team_leader')->postJson($this->calendar(), ['title' => 'Roof ladders', ...self::FIELDS])->assertCreated();
        Http::preventStrayRequests();
        $this->postJson($this->calendar('-export/google'), ['layout' => 'strategy'])->assertUnprocessable()->assertJsonValidationErrors('google');
        $this->assertSame(0, ClientDocument::query()->count());

        PlatformIntegration::query()->updateOrCreate(['provider' => PlatformIntegrationProvider::Google], ['status' => 'connected', 'connected_at' => now()->subDay(),
            'credentials' => ['client_secret' => 's', 'access_token' => 't', 'refresh_token' => 'r', 'expires_at' => now()->addHour()->getTimestamp()],
            'settings' => ['client_id' => 'app', 'workspace_id' => $this->space->id, 'account_name' => 'a@agency.example', 'scope' => 'https://www.googleapis.com/auth/spreadsheets']]);
        Http::fake(['sheets.googleapis.com/*' => Http::response(['spreadsheetId' => 'abc', 'spreadsheetUrl' => 'https://docs.google.com/spreadsheets/d/abc/edit'])]);
        $this->postJson($this->calendar('-export/google'), ['layout' => 'strategy'])->assertCreated()->assertJsonPath('data.url', 'https://docs.google.com/spreadsheets/d/abc/edit');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['sheets'][0]['data'][0]['rowData'][1]['values'][1]['userEnteredValue'] === ['stringValue' => 'Roof ladders']);
        $this->assertSame('content', ClientDocument::query()->sole()->folder->value);
    }

    public function test_an_excel_file_keeps_odd_text(): void
    {
        $this->assertStringContainsString("a,\"'+1\"", str_replace("'+1", "\"'+1\"", (new ExcelFile([['a', '+1']]))->csv()));
        $this->assertNotSame('', (new ExcelFile([["\x01<&>"]], 'A/B:C'))->excel());
    }
}
