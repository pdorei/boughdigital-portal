<?php

namespace Tests\Feature\Security;

use App\Enums\IntegrationProvider;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Models\InboxMessage;
use App\Models\Invoice;
use App\Models\PlatformIntegration;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Connectors\GmailService;
use App\Services\Connectors\GoogleApi;
use App\Services\Connectors\ServiceConnections;
use App\Services\Connectors\WhatsAppService;
use App\Services\Connectors\WordPressService;
use App\Services\Connectors\XeroService;
use App\Services\Messaging\OutboundMail;
use App\Services\Queue\QueueHealth;
use App\Services\Semrush\SemrushClient;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\UpworkOAuthService;
use App\Services\Web\PublicPage;
use App\Support\OfflineMode;
use Closure;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;
use Throwable;

/**
 * No automated test may reach a real service: no email, sign-in, proposal, publication, invoice, message or paid
 * request. Every case here is fully connected and really tries, without a prepared answer.
 */
class OutsideRequestsTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        config(['upwork.driver' => 'graphql', 'portal.live_services' => true]);
        $this->connectUpwork();
        $this->connectClaude();
        $scope = implode(' ', array_map(fn ($name) => "https://www.googleapis.com/auth/$name", array_keys(ServiceConnections::GOOGLE_FEATURES)));
        foreach ([Provider::Google, Provider::Xero, Provider::WhatsApp, Provider::GooglePlaces, Provider::Semrush, Provider::Slack] as $provider) {
            PlatformIntegration::query()->create(['provider' => $provider, 'status' => 'connected', 'connected_at' => now()->subDay(),
                'credentials' => ['client_secret' => 's', 'access_token' => 't', 'refresh_token' => 'r', 'expires_at' => now()->addHour()->getTimestamp(), 'api_key' => 'k', 'app_secret' => 's', 'webhook' => 'https://hooks.slack.com/services/x'],
                'settings' => ['client_id' => 'app', 'workspace_id' => $this->space->id, 'account_name' => 'x@agency.example', 'scope' => $scope, 'tenant_id' => 'tenant', 'phone_number_id' => '1', 'business_id' => '2']]);
        }
    }

    /** @return array<string, array{0: Closure(self): mixed}> */
    public static function attempts(): array
    {
        return [
            'sign in to Upwork' => [fn (self $test) => app(UpworkOAuthService::class)->completeAuthorization('code', $test->people['owner'])],
            'send something to Upwork' => [fn () => app(GraphqlUpworkClient::class)->post('mutation { createJobProposal { id } }', [], 'submit')],
            'send with Gmail' => [fn (self $test) => app(GmailService::class)->send($test->space->id, 'someone@client.example', 'Subject', 'Body')],
            'call Google' => [fn (self $test) => app(GoogleApi::class)->call($test->space->id, 'drive.file', 'POST', 'https://docs.googleapis.com/v1/documents', ['json' => []], writes: true)],
            'send a WhatsApp message' => [function (self $test) {
                config(['portal.outbound_mail' => 'mail']);
                $asked = InboxMessage::query()->create(['workspace_id' => $test->space->id, 'client_id' => $test->account->id, 'channel' => 'whatsapp', 'from_name' => 'Kim', 'from_address' => '61400000000', 'body' => 'Hi', 'received_at' => now()]);

                return app(WhatsAppService::class)->send($test->space->id, '61400000000', 'Hello', $asked);
            }],
            'make an invoice in Xero' => [function (self $test) {
                $invoice = Invoice::query()->create(['workspace_id' => $test->space->id, 'client_id' => $test->account->id, 'number' => '12', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-08', 'currency' => 'AUD', 'gst' => true, 'subtotal' => 100, 'gst_amount' => 10, 'total' => 110, 'rate_to_aud' => 1, 'status' => 'issued', 'period' => '2026-12-01']);
                $invoice->lines()->create(['workspace_id' => $test->space->id, 'description' => 'Article', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100]);

                return app(XeroService::class)->sendInvoice($invoice->refresh(), $test->people['owner']);
            }],
            'publish on WordPress' => [function (self $test) {
                $test->app->instance(PublicPage::class, new PublicPage(fn (): array => ['93.184.216.34']));
                $test->account->integrations()->create(['provider' => IntegrationProvider::WordPress, 'auth_type' => 'reference', 'status' => 'connected', 'connected_at' => now(), 'credentials' => ['reference' => 'https://acorn.example', 'username' => 'u', 'app_password' => 'p']]);

                return app(WordPressService::class)->draft($test->piece(['stage' => 'approved', 'content_body' => 'Text', 'title' => 'Title']), $test->people['admin']);
            }],
            'post to Slack' => [fn () => Http::post('https://hooks.slack.com/services/x', ['text' => 'Hello'])],
            'pay for a Claude answer' => [fn () => app(ClaudeClient::class)->message('claude-haiku-5-5', 'system', 'prompt')],
            'pay for Semrush figures' => [fn () => app(SemrushClient::class)->overview('acorn.example', 'au')],
            'any other address' => [fn () => Http::post('https://example.com/pay')],
        ];
    }

    #[DataProvider('attempts')]
    public function test_a_connected_service_cannot_be_reached(Closure $attempt): void
    {
        try {
            $attempt($this);
        } catch (Throwable $exception) {
            for ($cause = $exception; $cause && ! $cause instanceof StrayRequestException; $cause = $cause->getPrevious());
            $this->assertNotNull($cause, 'It has to stop at the guard, not for another reason: '.$exception::class.': '.$exception->getMessage());

            return;
        }
        $this->fail('The request was not stopped.');
    }

    public function test_a_sign_in_that_nobody_started_asks_nothing(): void
    {
        $this->as('owner')->get('/admin/connections/xero/callback?code=a&state=b')->assertRedirect();
        $this->as('owner')->get('/admin/connections/upwork/callback?code=a&state=b');
        $this->as('owner')->get('/admin/connections/google/callback?code=a&state=b');
        $this->assertCount(0, Http::recorded(), 'Nothing was even prepared for sending.');
    }

    public function test_email_stays_in_memory_and_is_simulated(): void
    {
        $this->assertSame(['array', 'dry_run', 'sync', 'local'], [config('mail.default'), env('PORTAL_OUTBOUND_MAIL'), config('queue.default'), config('filesystems.default')]);
        $this->assertSame('simulated', app(OutboundMail::class)->send('someone@client.example', 'Subject', 'Body'));
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        config(['portal.outbound_mail' => 'mail']);
        $this->assertSame('mail', app(OutboundMail::class)->send('someone@client.example', 'Subject', 'Body'));
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages(), 'Even when it is switched on, it does not leave.');
        $this->assertSame('127.0.0.1', config('mail.mailers.smtp.host'));
    }

    public function test_file_storage_at_amazon_is_not_reached(): void
    {
        config(['filesystems.disks.s3' => [...config('filesystems.disks.s3'), 'key' => 'k', 'secret' => 's', 'region' => 'ap-southeast-2', 'bucket' => 'b', 'retries' => 0, 'throw' => true]]);
        Storage::forgetDisk('s3');
        try {
            Storage::disk('s3')->put('a.txt', 'x');
            $this->fail('The file was stored.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('Nothing was sent to', $exception->getPrevious()?->getMessage().$exception->getMessage());
        }
    }

    public function test_no_key_of_this_computer_reaches_a_test(): void
    {
        foreach (['portal.semrush.key', 'portal.slack.webhook', 'logging.channels.slack.url', 'filesystems.disks.s3.key', 'filesystems.disks.s3.secret', 'services.postmark.key', 'services.resend.key', 'mail.mailers.smtp.password'] as $key) {
            $this->assertTrue(blank(config($key)), "$key is set during tests.");
        }
        $xml = simplexml_load_file(base_path('phpunit.xml'));
        foreach ($xml->xpath('//env[contains(@name,"KEY") or contains(@name,"SECRET") or contains(@name,"PASSWORD") or contains(@name,"MAIL") or contains(@name,"DRIVER") and @name!="APP_MAINTENANCE_DRIVER"]') as $env) {
            $this->assertSame('true', (string) $env['force'], "$env[name] can be overruled by .env.");
        }
    }

    /** Offline mode does the same for the portal that browser tests open. */
    public function test_offline_mode_stops_everything_but_this_computer(): void
    {
        config(['portal.offline' => true, 'portal.outbound_mail' => 'gmail', 'mail.default' => 'smtp']);
        OfflineMode::apply();
        $this->assertSame(['dry_run', false, 'fake', 'array'], [config('portal.outbound_mail'), config('portal.live_services'), config('upwork.driver'), config('mail.default')]);

        Http::fake(['http://127.0.0.1/*' => Http::response('here')]);
        $this->assertSame('here', Http::get('http://127.0.0.1/x')->body());
        foreach (['https://www.upwork.com/api/v3/oauth2/token', 'https://api.anthropic.com/v1/messages', 'https://127.0.0.1.example.com/'] as $address) {
            try {
                Http::fake([$address => Http::response('reached')])->post($address);
                $this->fail("$address was reached.");
            } catch (ConnectionException $exception) {
                $this->assertStringContainsString('works offline', $exception->getMessage());
            }
        }
    }

    /** A new way to the internet has to go through Laravel's client, or the guard does not see it. */
    public function test_the_code_has_no_other_way_out(): void
    {
        $found = [];
        foreach (['app', 'routes', 'database'] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php' && preg_match('/\b(curl_init|curl_multi_init|fsockopen|pfsockopen|stream_socket_client|SoapClient|ftp_connect|mail)\s*\(|new \\\\?(GuzzleHttp\\\\)?Client\(|S3Client|file_get_contents\(\s*[\'"]https?:/', (string) preg_replace('~/\*.*?\*/|//[^\n]*|->mail\(|function mail\(|::mail\(~s', '', (string) file_get_contents($file->getPathname())), $match)) {
                    $found[] = str_replace(base_path().'/', '', $file->getPathname()).": $match[0]";
                }
            }
        }
        $this->assertSame([], $found);

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('tests'), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getPathname() !== __FILE__) {
                $this->assertDoesNotMatchRegularExpression('/allowStrayRequests|preventStrayRequests\(\s*false/', (string) file_get_contents($file->getPathname()), $file->getFilename());
            }
        }
    }

    /** With everything connected, a full round of the schedule sends nothing by itself that a test did not prepare. */
    public function test_the_schedule_cannot_send_anything(): void
    {
        config(['queue.default' => 'database']);
        foreach (app(Schedule::class)->events() as $event) {
            if (! $event instanceof CallbackEvent) {
                continue;
            }
            rescue(fn () => $event->run($this->app), report: false);
        }
        $waiting = DB::table('jobs')->count();
        $this->assertGreaterThan(10, $waiting);
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--queue' => implode(',', QueueHealth::names())]);
        $this->assertCount(0, Http::recorded());
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }
}
