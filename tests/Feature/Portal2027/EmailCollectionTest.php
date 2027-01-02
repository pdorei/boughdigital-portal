<?php

namespace Tests\Feature\Portal2027;

use App\Enums\PlatformIntegrationProvider;
use App\Jobs\Connectors\FindLeads;
use App\Jobs\Sales\BuildProposal;
use App\Jobs\Sales\PrepareProposals;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\PlatformIntegration;
use App\Services\Web\PublicPage;
use App\Services\Web\WebsiteReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Addresses on websites are never saved, whichever way the website is read. */
class EmailCollectionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    /** Every way a page can show an address, on every page that is read. */
    private const PAGES = [
        'https://roofs.example' => '<title>owner@roofs.example | Roofs</title><meta name="description" content="Mail desk@roofs.example"><body><a href="mailto:hi@roofs.example">Mail</a> or write to text@roofs.example <a href="/services">Services</a> <a href="/contact?to=form@roofs.example">Contact</a></body>',
        'https://roofs.example/services' => '<title>Ask team@roofs.example</title><body>Prices from sales@roofs.example</body>',
        'https://roofs.example/contact?to=form@roofs.example' => '<body>office@roofs.example <form><textarea></textarea></form></body>',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->app->instance(PublicPage::class, new PublicPage(fn () => ['93.184.216.34']));
        Http::preventStrayRequests();
    }

    private function outside(bool $claude = true): void
    {
        if ($claude) {
            $this->connectClaude();
        }
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'anthropic')) {
                $this->assertStringNotContainsString('@roofs.example', $request->body(), 'Claude does not get an address either.');

                return $this->claudeResponse(json_encode(str_contains($request->body(), 'Title:') ? ['strengths' => ['Clear offer'], 'improvements' => []] : ['headline' => 'Hello', 'findings' => ['One'], 'gaps' => [], 'quick_wins' => [], 'plan' => []]));
            }
            if (str_contains($url, 'places.googleapis')) {
                return Http::response(['places' => [['id' => 'p1', 'websiteUri' => 'https://roofs.example', 'rating' => 5, 'userRatingCount' => 9]]]);
            }

            return Http::response(self::PAGES[urldecode($url)] ?? '', isset(self::PAGES[urldecode($url)]) ? 200 : 404);
        });
    }

    private function assertNothingCollected(): void
    {
        foreach (['leads', 'lead_proposals', 'lead_messages', 'outreach_sends', 'inbox_messages', 'client_contacts', 'user_notifications', 'ai_runs', 'activity_log'] as $table) {
            $this->assertStringNotContainsString('@roofs.example', DB::table($table)->get()->toJson(), $table);
        }
    }

    private function newLead(array $data = []): Lead
    {
        return $this->lead(['company' => 'Roofs', 'website' => 'https://roofs.example', 'email' => null, ...$data]);
    }

    public function test_collecting_is_off_unless_the_server_says_exactly_true(): void
    {
        $this->assertFalse(config('portal.collect_website_emails'));
        $this->outside(false);
        $reader = app(WebsiteReader::class);
        foreach ([null, false, 0, 1, 'true', 'false'] as $value) {
            config(['portal.collect_website_emails' => $value]);
            $this->assertNull($reader->contact($reader->read('https://roofs.example'))['email']);
        }
        config(['portal.collect_website_emails' => true]);
        $this->assertSame('hi@roofs.example', $reader->read('https://roofs.example')['email'], 'The pages do show one.');
        $this->assertFalse(config('portal.staging_overrides')['portal.collect_website_emails']);
    }

    public function test_a_proposal_page_keeps_the_contact_page_and_no_address(): void
    {
        $this->outside();
        $lead = $this->newLead();
        $answer = $this->as('sales')->postJson($this->url("sales/leads/$lead->id/proposal"))->assertOk()->assertJsonPath('data.proposal.stage', 'ready');
        $this->assertStringNotContainsString('@roofs.example', $answer->getContent());
        $this->assertSame([null, 'https://roofs.example/contact'], [$lead->refresh()->email, $lead->contact_form_url]);
        $this->assertNothingCollected();
    }

    public function test_a_retry_and_a_rebuild_collect_nothing(): void
    {
        $this->outside(false);
        $lead = $this->newLead();
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/proposal"))->assertOk()->assertJsonPath('data.proposal.stage', 'blocked');
        $this->postJson($this->url("sales/leads/$lead->id/proposal"))->assertOk()->assertJsonPath('data.proposal.stage', 'blocked');
        $this->assertNothingCollected();
        $this->connectClaude();
        $this->postJson($this->url("sales/leads/$lead->id/proposal"))->assertOk()->assertJsonPath('data.proposal.stage', 'ready');
        $this->postJson($this->url("sales/leads/$lead->id/proposal"), ['rebuild' => true])->assertOk()->assertJsonPath('data.proposal.stage', 'ready');
        $this->assertNothingCollected();
        $this->assertSame(1, LeadProposal::query()->count());
    }

    #[DataProvider('searches')]
    public function test_the_google_search_saves_a_lead_without_an_address(bool $proposals): void
    {
        $this->outside();
        PlatformIntegration::query()->create(['provider' => PlatformIntegrationProvider::GooglePlaces, 'status' => 'connected', 'connected_at' => now(), 'credentials' => ['api_key' => 'k'], 'settings' => ['workspace_id' => $this->space->id]]);
        $type = $this->as('sales')->getJson($this->url('sales/options'))->json('data.types.0.value');
        $this->postJson($this->url('sales/finder'), ['query' => 'roofs', 'count' => 5, 'dry_run' => false, 'sales_type_id' => $type, 'proposals' => $proposals])->assertOk();
        $lead = Lead::query()->sole();
        $this->assertSame(['Roofs', null, 'https://roofs.example/contact', $proposals], [$lead->company, $lead->email, $lead->contact_form_url, $lead->proposal !== null]);
        // The same search once more, as a worker would run it.
        FindLeads::dispatchSync($this->space->id, $this->people['sales']->id, 'roofs', 5, $type, $proposals);
        $this->assertSame(1, Lead::query()->count());
        $this->assertNothingCollected();
    }

    public static function searches(): array
    {
        return ['leads only' => [false], 'with proposal pages' => [true]];
    }

    public function test_background_jobs_collect_nothing_with_automatic_sending_on(): void
    {
        $this->outside();
        $this->as('sales')->patchJson($this->url('sales/schedule'), ['daily_limit' => 40, 'weekends' => true, 'automatic' => true])->assertOk();
        $lead = $this->newLead();
        PrepareProposals::dispatchSync($this->space->id, $this->people['sales']->id, [$lead->id]);
        BuildProposal::dispatchSync($this->space->id, $lead->refresh()->proposal->id);
        $this->assertStringContainsString('contact form', $lead->proposal->refresh()->stage_note);
        $this->assertSame(0, $lead->sends()->count(), 'There is nobody to write to.');
        $this->assertNothingCollected();
    }

    public function test_an_address_a_person_enters_or_imports_stays(): void
    {
        $this->outside();
        $typed = $this->as('sales')->postJson($this->url('sales/leads'), ['company' => 'Typed', 'website' => 'roofs.example', 'email' => 'jo@typed.example', 'email_source' => 'referral'])->assertCreated()->json('data.id');
        $this->postJson($this->url("sales/leads/$typed/proposal"))->assertOk()->assertJsonPath('data.email', 'jo@typed.example');
        $file = UploadedFile::fake()->createWithContent('l.csv', "Company,Website,Email,Contact form\nImported,imported.example,sam@imported.example,imported.example/write\n");
        $type = $this->getJson($this->url('sales/options'))->json('data.types.0.value');
        $this->post($this->url('sales/import'), ['file' => $file, 'sales_type_id' => $type, 'email_source' => 'list', 'proposals' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.created', 1);
        $lead = Lead::query()->where('company', 'Imported')->sole();
        $this->assertSame(['sam@imported.example', 'https://imported.example/write'], [$lead->email, $lead->contact_form_url]);
        $this->assertNothingCollected();
    }
}
