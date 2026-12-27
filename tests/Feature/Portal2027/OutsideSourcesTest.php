<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Notifications\SendNotificationCopies;
use App\Jobs\People\PullUpdates;
use App\Jobs\Sales\BuildProposal;
use App\Models\ClientDocument;
use App\Models\LeadProposal;
use App\Models\NewsItem;
use App\Models\PlatformIntegration;
use App\Models\Prompt;
use App\Models\UpdateSource;
use App\Models\UserNotification;
use App\Services\Ai\AiService;
use App\Services\Ai\DefaultPrompts;
use App\Services\Messaging\OutboundMail;
use App\Services\Notifications\NotificationCopies;
use App\Services\Notifications\PortalNotifier;
use App\Services\Web\PageUnavailable;
use App\Services\Web\PublicPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Reading public pages, and what is made from them. */
class OutsideSourcesTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    private const HOME = '<html><head><title>Harbour Plumbing</title><meta name="description" content="Plumbers"><script>secret()</script></head><body><h1>Pipes fixed today</h1><a href="/contact-us">Contact</a></body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->app->instance(PublicPage::class, new PublicPage(fn (string $host): array => match (true) {
            $host === 'inside.example' => ['10.0.0.8'], $host === 'mixed.example' => ['93.184.216.34', '127.0.0.1'], str_ends_with($host, '.example') => ['93.184.216.34'], default => [],
        }));
    }

    /** @param array<string, mixed> $answers part of the prompt text => answer */
    private function outside(array $pages, array $answers = []): void
    {
        if ($answers) {
            $this->connectClaude();
        }
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($pages, $answers) {
            if (str_contains($request->url(), 'anthropic')) {
                foreach ($answers as $part => $answer) {
                    if (str_contains($request->body(), $part)) {
                        return $this->claudeResponse(is_string($answer) ? $answer : json_encode($answer));
                    }
                }

                return Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'No answer prepared']], 400);
            }

            return $pages[$request->url()] ?? Http::response('', 404);
        });
    }

    public function test_only_public_addresses_are_read_also_after_a_redirect(): void
    {
        $this->outside([
            'https://ok.example' => Http::response('fine'), 'https://moved.example' => Http::response('', 302, ['Location' => 'https://ok.example']),
            'https://trap.example' => Http::response('', 302, ['Location' => 'http://inside.example/admin']), 'https://loop.example' => Http::response('', 302, ['Location' => 'https://loop.example']),
        ]);
        $pages = app(PublicPage::class);
        $this->assertSame('fine', $pages->get('https://moved.example')['body']);
        foreach (['http://inside.example', 'https://mixed.example', 'https://trap.example', 'https://loop.example', 'http://127.0.0.1', 'http://169.254.169.254/latest/meta-data', 'http://[::1]/', 'http://2130706433/', 'https://ok.example:8443', 'https://user:pass@ok.example', 'file:///etc/passwd', 'ftp://ok.example', 'https://unknown.test', 'nonsense'] as $url) {
            try {
                $pages->get($url);
                $this->fail("$url was read.");
            } catch (PageUnavailable) {
                $this->addToAssertionCount(1);
            }
        }
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'inside.example') || str_contains($request->url(), 'mixed.example'));
    }

    public function test_new_items_from_accepted_sources_are_added_once_and_summarised(): void
    {
        $feed = fn (string $extra = '') => '<?xml version="1.0"?><rss><channel>'
            .'<item><title>Search &amp; content</title><link>https://news.example/a</link><description>&lt;p&gt;Long &lt;b&gt;text&lt;/b&gt;&lt;/p&gt;</description><pubDate>'.now()->subDay()->toRssString().'</pubDate></item>'
            .'<item><title>Elsewhere</title><link>https://other.example/b</link></item><item><title>Bad</title><link>javascript:alert(1)</link></item>'
            .'<item><title>Old</title><link>https://news.example/old</link><pubDate>'.now()->subDays(60)->toRssString().'</pubDate></item>'.$extra.'</channel></rss>';
        $pages = ['https://news.example' => Http::response('<html><head><link rel="alternate" type="application/rss+xml" href="/feed"></head></html>'), 'https://news.example/feed' => Http::response($feed()), 'https://evil.example' => Http::response('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&a;</title><link>https://evil.example/1</link></item></channel></rss>')];
        foreach (['https://news.example' => 'website', 'https://evil.example' => 'website', 'https://www.linkedin.com/company/x' => 'linkedin'] as $url => $type) {
            UpdateSource::query()->create(['workspace_id' => $this->space->id, 'url' => $url, 'type' => $type]);
        }
        $this->outside($pages, ['Search & content' => ['items' => [['item' => 0, 'summary' => 'Search changed.', 'tags' => ['SEO', 'seo', 'Search']]]]]);
        PullUpdates::dispatchSync($this->space->id);
        PullUpdates::dispatchSync($this->space->id);

        $item = NewsItem::query()->sole();
        $this->assertSame(['Search & content', 'Search changed.', 'claude', ['seo', 'search']], [$item->title, $item->summary, $item->summary_by, $item->tags]);
        $sources = $this->as('admin')->getJson($this->url('people/news'))->assertOk()->json('sources');
        $this->assertSame([true, false, true], array_map(fn ($source) => $source['last_error'] !== null, $sources));

        // Without Claude the feed's own words are used.
        NewsItem::query()->delete();
        PlatformIntegration::query()->delete();
        PullUpdates::dispatchSync($this->space->id);
        $this->assertSame(['Long text', 'source'], array_values(NewsItem::query()->sole()->only(['summary', 'summary_by'])));

        Queue::fake();
        $this->as('admin')->postJson($this->url('people/news-pull'))->assertOk();
        Queue::assertPushed(PullUpdates::class, fn ($job) => $job->workspaceId === $this->space->id);
        $this->as('writer')->postJson($this->url('people/news-pull'))->assertNoAccess();
    }

    public function test_a_proposal_reviews_the_website_and_finds_a_contact(): void
    {
        $this->outside(['https://harbour.example' => Http::response(self::HOME), 'https://harbour.example/contact-us' => Http::response('<a href="mailto:Office@harbour.example?subject=Hi">Mail</a>')], [
            'Pipes fixed today' => ['strengths' => ['Clear <b>offer</b>'], 'improvements' => ['Add prices']],
            'Clear offer Add prices' => ['headline' => 'Hello', 'findings' => ['One'], 'gaps' => [], 'quick_wins' => [], 'plan' => []],
        ]);
        $lead = $this->lead(['email' => null]);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/proposal"))->assertSuccessful();
        $proposal = LeadProposal::query()->sole();
        $this->assertSame(['ready', null, 'https://harbour.example/contact-us'], [$proposal->stage->value, $lead->refresh()->email, $lead->contact_form_url]);
        $this->assertSame(['Clear offer'], $proposal->website_review['strengths']);
        $this->assertSame(['Semrush is not connected, so only figures on the lead are used.', 'There is no email address. The site has a contact page.'], $proposal->website_review['missing']);
        // The review is for staff; the public page shows only the written proposal.
        $proposal->update(['is_public' => true]);
        auth()->logout();
        $this->get(route('proposal.show', $proposal->slug))->assertOk()->assertDontSee('office@harbour.example')->assertDontSee('Add prices');
    }

    public function test_semrush_figures_never_replace_figures_on_the_lead(): void
    {
        config(['portal.semrush.key' => 'k']);
        $this->outside([], ['Harbour' => ['headline' => 'Hello', 'findings' => [], 'gaps' => [], 'quick_wins' => [], 'plan' => []]]);
        Http::swap(new Factory);
        Http::fake(fn (Request $request) => match (true) {
            str_contains($request->url(), 'type=domain_ranks') => Http::response("Domain;Organic Keywords;Organic Traffic\nharbour.example;55;900"),
            str_contains($request->url(), 'type=domain_organic_organic') => Http::response("Domain;Competitor Relevance;Common Keywords\nrival.example;0.5;10"),
            str_contains($request->url(), 'type=domain_domains') => Http::response("Keyword;rival.example;Search Volume;CPC;Keyword Difficulty Index\na;4;100;2.50;30\nb;9;50;1.00;20"),
            default => Http::response(['type' => 'error', 'error' => ['message' => 'x']], 500),
        });
        $lead = $this->lead(['organic_traffic' => 1234]);
        $proposal = LeadProposal::query()->create(['workspace_id' => $this->space->id, 'lead_id' => $lead->id, 'slug' => 'x', 'stage' => 'queued']);
        BuildProposal::dispatchSync($this->space->id, $proposal->id);
        $this->assertSame([1234, 55, 2], array_values($lead->refresh()->only(['organic_traffic', 'organic_keywords', 'keyword_gap'])));
        $this->assertSame(['semrush', ['rival.example'], 300], array_map(fn ($key) => $proposal->refresh()->semrush_snapshot[$key], ['source', 'competitors', 'value']));
    }

    public function test_a_document_is_drafted_checked_and_then_saved(): void
    {
        Storage::fake(config('filesystems.private_disk', 'local'));
        $this->account->update(['website_url' => 'https://acorn.example']);
        $this->outside(['https://acorn.example' => Http::response(self::HOME)], ['Write this document: Tone of voice' => "## Voice\nPlain words."]);
        $base = "clients/{$this->account->id}/profile/checklist";
        $list = $this->as('team_leader')->getJson($this->url($base))->assertOk()->assertJsonPath('can.draft', true)->json('data');
        $type = collect($list)->firstWhere('name', 'Tone of voice');
        $this->assertSame('documents.voice', $type['prompt']);

        $this->postJson($this->url("$base/{$type['id']}/draft"))->assertOk()->assertJsonPath('data.text', "## Voice\nPlain words.");
        $this->assertSame(0, ClientDocument::query()->count(), 'A draft saves nothing.');
        $this->postJson($this->url("$base/{$type['id']}/document"), ['title' => 'Voice', 'text' => "## Voice\nPlain words."])->assertOk();
        $document = ClientDocument::query()->sole();
        $this->assertSame([$type['id'], false, 'Voice.docx'], [$document->document_type_id, (bool) $document->visible_to_client, $document->original_name]);

        $this->putJson($this->url("$base/{$type['id']}"), ['prompt' => 'documents.draft'])->assertNoAccess();
        $this->as('admin')->putJson($this->url("$base/{$type['id']}"), ['prompt' => 'documents.draft'])->assertOk();
        $this->assertSame('documents.draft', collect($this->getJson($this->url($base))->json('data'))->firstWhere('id', $type['id'])['prompt']);
        foreach (['writer', 'sales', 'client'] as $role) {
            $this->as($role)->postJson($this->url("$base/{$type['id']}/draft"))->assertNoAccess();
        }
    }

    public function test_an_untouched_prompt_follows_its_new_default_and_an_edited_one_does_not(): void
    {
        $ai = app(AiService::class);
        $prompt = $ai->find('sales.proposal');
        $prompt->currentVersion->update(['template' => 'Old default']);
        $this->assertSame([2, DefaultPrompts::all()['sales.proposal']['template']], [$ai->find('sales.proposal')->currentVersion->version, $ai->find('sales.proposal')->currentVersion->template]);

        $ai->saveVersion($this->people['owner'], Prompt::query()->where('key', 'sales.proposal')->sole(), ['system' => 'Mine', 'template' => 'Mine {{company}}']);
        $this->assertSame('Mine', $ai->find('sales.proposal')->currentVersion->system);
    }

    public function test_staff_can_have_copies_of_notifications_and_clients_never_do(): void
    {
        config(['portal.slack.webhook' => 'https://hooks.example/secret', 'portal.outbound_mail' => 'mail']);
        $this->as('writer')->post('/bough/profile/notifications', ['email' => '1', 'slack' => '1'])->assertRedirect();
        $this->people['client']->forceFill(['notification_copies' => ['email' => true, 'slack' => true]])->save();
        $sent = [];
        $this->mock(OutboundMail::class)->shouldReceive('send')->andReturnUsing(function (string $to) use (&$sent) {
            $sent[] = $to;

            return 'mail';
        });
        Http::fake(['hooks.example/*' => Http::response('ok')]);
        $people = [$this->people['writer'], $this->people['client'], $this->people['admin']];
        foreach ([1, 2] as $time) {
            app(PortalNotifier::class)->send($this->space->id, $people, 'test', 'New <!channel> work', 'my-work', 'one');
        }
        $this->assertSame(3, UserNotification::query()->where('event', 'test')->count());
        $this->assertSame([$this->people['writer']->email], $sent);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request['text'], 'QA Writer: New &lt;!channel&gt; work'));

        // Someone who left while the copy waited gets nothing.
        DB::table('workspace_user')->where('user_id', $this->people['writer']->id)->update(['is_active' => false]);
        (new SendNotificationCopies($this->space->id, [$this->people['writer']->id], 'Late', null))->handle(app(NotificationCopies::class));
        $this->assertCount(1, $sent);
    }
}
