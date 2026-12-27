<?php

namespace Tests\Feature\Upwork;

use App\Enums\LeadStatus;
use App\Enums\UpworkProposalStatus;
use App\Jobs\Upwork\ReadUpworkActivity;
use App\Models\Lead;
use App\Models\PlatformIntegration;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\User;
use App\Services\Upwork\Client\UpworkActivityClient;
use App\Services\Upwork\Client\UpworkBudgetExceededException;
use App\Services\Upwork\UpworkApiBudget;
use App\Services\Upwork\UpworkLeadService;
use App\Services\Upwork\UpworkSchemaCheck;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Reading after a proposal was sent is locked by default, reads only, stays in the budget and moves leads forward. */
class UpworkActivityTest extends TestCase
{
    use CreatesPortalFixtures;
    use RefreshDatabase;
    use UpworkFixtures;

    private UpworkProposal $proposal;

    private Lead $lead;

    private User $boss;

    private array $data = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        config(['upwork.driver' => 'graphql']);
        Http::preventStrayRequests();
        // Valid for the whole test, so moving the clock never asks for a new token.
        $upwork = $this->connectUpwork();
        $upwork->update(['credentials' => [...$upwork->credentials, 'expires_at' => now()->addDays(2)->getTimestamp()]]);
        $this->boss = $this->superAdmin();
        $job = UpworkJob::query()->create([
            'upwork_job_id' => '~01abc', 'title' => 'SEO writer', 'description' => 'Articles.', 'url' => 'https://www.upwork.com/jobs/~01abc', 'track' => 'content',
            'job_type' => 'hourly', 'first_seen_at' => now(), 'status' => 'accepted', 'raw' => ['id' => '9001'],
        ]);
        $this->proposal = UpworkProposal::query()->create(['upwork_job_id' => $job->id, 'bid_type' => 'hourly', 'cover_letter' => 'Hello', 'status' => UpworkProposalStatus::Sent, 'sent_at' => now()->subDay()]);
        $this->lead = app(UpworkLeadService::class)->add($this->proposal, $this->space->refresh(), $this->boss);
    }

    /** Everything a read needs: the server setting, the schema and the access check. */
    private function unlock(string ...$names): void
    {
        foreach ($names as $name) {
            config(["upwork.reads.$name" => true]);
        }
        $integration = PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
        $settings = $integration->settings;
        foreach ($names as $name) {
            $settings['schema_check']['groups'][$name] = ['ok' => true, 'missing' => []];
            $settings['reads'][$name] = ['access' => true, 'access_checked_at' => now()->addSecond()->toISOString()];
        }
        $integration->forceFill(['settings' => $settings])->save();
    }

    private function answer(array $data): void
    {
        if ($this->data === []) {
            Http::fake(['api.upwork.com/graphql' => fn () => Http::response(['data' => $this->data])]);
        }
        $this->data = $data;
    }

    private function room(string $author, array $more = []): array
    {
        return ['user' => ['id' => 'me'], 'roomList' => ['edges' => [['node' => [
            'id' => 'room_1', 'contractId' => null, 'vendorProposal' => ['id' => 'p1', 'marketplaceJobPosting' => ['id' => '9001']],
            'latestStory' => ['createdDateTime' => now()->subHour()->toISOString(), 'user' => ['id' => $author]], ...$more,
        ]]]]];
    }

    private function capability(string $name): array
    {
        return collect($this->actingAs($this->boss)->getJson('/admin/api/upwork/overview')->assertOk()->json('data.connection.capabilities'))->firstWhere('name', $name);
    }

    public function test_every_read_is_off_by_default_and_makes_no_call(): void
    {
        Http::fake();
        foreach (['messages', 'outcomes', 'contracts'] as $name) {
            $this->assertFalse(config("upwork.reads.$name"));
            $row = $this->capability($name);
            $this->assertFalse($row['on']);
            $this->assertFalse($row['can_check']);
            $this->assertStringContainsString('Switched off on the server', $row['reason']);
            $this->postJson("/admin/api/upwork/reads/$name/check")->assertUnprocessable();
            $this->postJson("/admin/api/upwork/reads/$name")->assertUnprocessable();
        }
        $this->assertFalse(config('upwork.automatic_checking'));
        $this->assertFalse($this->capability('automatic')['on']);
        app()->call([new ReadUpworkActivity, 'handle']);
        Http::assertNothingSent();
    }

    public function test_a_read_needs_the_schema_check_and_then_the_access_check(): void
    {
        config(['upwork.reads.messages' => true]);
        $this->assertStringContainsString('run the schema check', $this->capability('messages')['reason']);

        $integration = PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
        $integration->forceFill(['settings' => array_replace_recursive($integration->settings, ['schema_check' => ['groups' => ['messages' => ['ok' => false, 'missing' => ['Room.latestStory']]]]])])->save();
        $this->assertStringContainsString('Room.latestStory', $this->capability('messages')['reason']);
        $this->postJson('/admin/api/upwork/reads/messages/check')->assertUnprocessable();

        $integration->forceFill(['settings' => array_replace_recursive($integration->settings, ['schema_check' => ['groups' => ['messages' => ['ok' => true]]]])])->save();
        $this->assertTrue($this->capability('messages')['can_check']);
        $this->postJson('/admin/api/upwork/reads/messages')->assertUnprocessable();

        $this->answer($this->room('client'));
        $this->postJson('/admin/api/upwork/reads/messages/check')->assertOk();
        $this->assertTrue($this->capability('messages')['on']);
        // The check keeps nothing of the answer.
        $this->assertNull($this->proposal->refresh()->upwork_room_id);

        // Another connection can have other permissions.
        $this->travel(1)->minutes();
        PlatformIntegration::query()->where('provider', 'upwork')->update(['connected_at' => now()]);
        $this->assertFalse($this->capability('messages')['on']);
    }

    public function test_a_missing_permission_locks_the_read_and_says_what_to_do(): void
    {
        $this->unlock('messages');
        Http::fake(['api.upwork.com/graphql' => Http::response(['data' => null, 'errors' => [['message' => "The client or authentication token doesn't have enough oauth2 permissions/scopes to access: [Query.roomList]"]]])]);
        $this->actingAs($this->boss)->postJson('/admin/api/upwork/reads/messages')->assertUnprocessable();
        $row = $this->capability('messages');
        $this->assertFalse($row['on']);
        $this->assertStringContainsString('Messaging - Read-Only Access', $row['reason']);
        $this->assertStringContainsString('roomList', $row['last_error']);
        // The connection itself still works.
        $this->assertTrue($this->getJson('/admin/api/upwork/overview')->json('data.connection.connected'));
    }

    public function test_a_client_reply_moves_the_lead_once_and_our_own_message_does_not(): void
    {
        $this->unlock('messages');
        $this->answer($this->room('me'));
        app()->call([new ReadUpworkActivity, 'handle']);
        $this->assertNull($this->proposal->refresh()->client_replied_at);
        $this->assertSame(LeadStatus::Sent, $this->lead->refresh()->status);

        $this->travel(2)->hours();
        $this->answer($this->room('client', ['contractId' => 'c1']));
        app()->call([new ReadUpworkActivity, 'handle']);
        $this->assertNotNull($this->proposal->refresh()->client_replied_at);
        $this->assertSame('c1', $this->proposal->upwork_contract_id);
        $this->assertSame(LeadStatus::Replied, $this->lead->refresh()->status);

        // What a person chose afterwards stays, and it is not due again within the hour.
        $this->lead->update(['status' => LeadStatus::Lost]);
        app()->call([new ReadUpworkActivity, 'handle']);
        Http::assertSentCount(2);
        $this->travel(2)->hours();
        app()->call([new ReadUpworkActivity, 'handle']);
        $this->assertSame(LeadStatus::Lost, $this->lead->refresh()->status);
        Http::assertSent(fn (Request $request) => ! str_contains($request['query'], 'mutation') && ! str_contains($request['query'], 'message') && ! str_contains($request->body(), 'objectReferenceId'));
    }

    /** A queue worker reads for the platform, which has no workspace rows of its own. */
    public function test_the_scheduled_read_moves_the_lead_from_the_platform_context(): void
    {
        $this->unlock('messages');
        $this->answer($this->room('client'));
        $this->asPortalRole(fn () => DatabaseContext::forPlatform(fn () => app()->call([new ReadUpworkActivity, 'handle'])));
        $this->assertNotNull($this->proposal->refresh()->client_replied_at);
        $this->assertSame(LeadStatus::Replied, $this->lead->refresh()->status);
    }

    public function test_a_refused_read_closes_only_itself(): void
    {
        $this->unlock('messages', 'outcomes');
        Http::fake(['api.upwork.com/graphql' => Http::sequence()->push('Forbidden', 403)->push(['data' => null, 'errors' => [['message' => 'No', 'extensions' => ['code' => 'UNAUTHORIZED']]]])]);
        foreach (['messages', 'outcomes'] as $name) {
            $this->actingAs($this->boss)->postJson("/admin/api/upwork/reads/$name")->assertUnprocessable();
            $this->assertFalse($this->capability($name)['on']);
        }
        $this->assertTrue($this->getJson('/admin/api/upwork/overview')->json('data.connection.connected'));
    }

    public function test_an_incomplete_answer_is_an_error_and_not_an_empty_list(): void
    {
        $this->unlock('messages');
        $this->proposal->forceFill(['upwork_room_id' => 'room_1'])->save();
        Http::fake(['api.upwork.com/graphql' => Http::response(['data' => ['user' => ['id' => 'me'], 'roomStories' => null], 'errors' => [['message' => 'Rooms are down', 'path' => ['roomStories']]]])]);
        $this->actingAs($this->boss)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/messages")->assertUnprocessable();
        $this->assertStringContainsString('Rooms are down', $this->capability('messages')['last_error']);
    }

    public function test_a_contract_upwork_leaves_out_does_not_keep_others_waiting(): void
    {
        $this->unlock('contracts');
        $this->proposal->forceFill(['upwork_contract_id' => 'gone', 'updated_at' => now()->subDays(3)])->save();
        $this->answer(['contractList' => ['contracts' => []]]);
        app()->call([new ReadUpworkActivity, 'handle']);
        $this->assertTrue($this->proposal->refresh()->updated_at->gt(now()->subMinute()));
    }

    public function test_the_schema_check_is_renewed_only_when_a_read_is_allowed(): void
    {
        $this->travel(2)->days();
        Http::fake(['api.upwork.com/graphql' => Http::response(['data' => ['x' => null]])]);
        PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail()->forceFill(['last_error' => null])->save();
        $row = PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
        $row->update(['credentials' => [...$row->credentials, 'expires_at' => now()->addDays(2)->getTimestamp()]]);
        app()->call([new ReadUpworkActivity, 'handle']);
        Http::assertNothingSent();
        config(['upwork.reads.messages' => true]);
        app()->call([new ReadUpworkActivity, 'handle']);
        app()->call([new ReadUpworkActivity, 'handle']);
        Http::assertSentCount(1);
    }

    public function test_outcomes_and_contracts_are_followed(): void
    {
        $this->unlock('outcomes', 'contracts');
        Http::fake(['api.upwork.com/graphql' => function (Request $request) {
            if (str_contains($request['query'], 'contractList')) {
                return Http::response(['data' => ['contractList' => ['contracts' => [['id' => 'c1', 'status' => 'ACTIVE']]]]]);
            }
            $hired = $request['variables']['filter']['status_eq'] === 'Hired';

            return Http::response(['data' => ['vendorProposals' => ['edges' => $hired ? [['node' => ['id' => 'x', 'marketplaceJobPosting' => ['id' => '9001']]]] : []]]]);
        }]);
        $this->proposal->forceFill(['upwork_contract_id' => 'c1'])->save();
        app()->call([new ReadUpworkActivity, 'handle']);
        $this->proposal->refresh();
        $this->assertSame('Hired', $this->proposal->upwork_state);
        $this->assertSame('ACTIVE', $this->proposal->upwork_contract_state);
        $this->assertSame(LeadStatus::Won, $this->lead->refresh()->status);
        $this->assertNotNull($this->lead->won_at);
    }

    public function test_messages_are_shown_and_not_stored(): void
    {
        $this->unlock('messages');
        $this->proposal->forceFill(['upwork_room_id' => 'room_1'])->save();
        $this->answer(['user' => ['id' => 'me'], 'roomStories' => ['edges' => [
            ['node' => ['id' => 's1', 'createdDateTime' => now()->toISOString(), 'user' => ['id' => 'client'], 'message' => 'Secret client words']],
            ['node' => ['id' => 's2', 'createdDateTime' => now()->toISOString(), 'user' => ['id' => 'me'], 'message' => 'Thanks']],
        ]]]);
        $this->actingAs($this->boss)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/messages")->assertOk()
            ->assertJsonPath('data.0.from', 'Client')->assertJsonPath('data.0.text', 'Secret client words')->assertJsonPath('data.1.from', 'You');
        foreach (['upwork_proposals', 'platform_integrations', 'activity_log', 'leads'] as $table) {
            $this->assertStringNotContainsString('Secret client words', DB::table($table)->get()->toJson());
        }
    }

    public function test_reading_stops_at_its_own_limit_and_leaves_calls_for_people(): void
    {
        $budget = app(UpworkApiBudget::class);
        config(['upwork.budget.activity_daily_calls' => 2]);
        $budget->reserve('rooms');
        $budget->reserve('outcomes');
        $this->assertSame(0, $budget->remaining('contracts'));
        try {
            $budget->reserve('contracts');
            $this->fail('The limit was ignored.');
        } catch (UpworkBudgetExceededException) {
            $this->assertSame(2, $budget->usage()['calls']);
        }
        config(['upwork.budget.activity_daily_calls' => 60]);
        DB::table('upwork_api_usage')->update(['calls' => 450, 'discovery_calls' => 450]);
        $this->assertSame(0, $budget->remaining('rooms'));
        $this->assertSame(50, $budget->remaining('submit'));
    }

    public function test_the_extra_schema_groups_never_lock_search_or_sending(): void
    {
        $this->assertSame(['discovery', 'apply', 'connects'], array_keys(UpworkSchemaCheck::groups()));
        config(['upwork.reads.contracts' => true]);
        $this->assertSame(['discovery', 'apply', 'connects', 'contracts'], array_keys(UpworkSchemaCheck::groups()));
        foreach ((new \ReflectionClass(UpworkActivityClient::class))->getConstants() as $value) {
            $this->assertStringNotContainsString('mutation', is_string($value) ? $value : '');
        }
    }

    public function test_only_a_super_admin_reads_and_no_secret_is_returned(): void
    {
        $this->unlock('messages');
        Http::fake();
        foreach (['admin', 'sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
            foreach (['reads/messages/check', 'reads/messages', "proposals/{$this->proposal->id}/messages"] as $path) {
                $status = $this->as($role)->postJson("/admin/api/upwork/$path")->status();
                // With database rules on, the proposal does not even exist for this person.
                $this->assertContains($status, str_contains($path, 'messages') && str_contains($path, 'proposals') ? [403, 404] : [403], "$role $path");
            }
        }
        $this->actingAs($this->boss)->postJson('/admin/api/upwork/reads/anything')->assertNotFound();
        $body = $this->getJson('/admin/api/upwork/overview')->assertOk()->getContent();
        foreach ([self::UPWORK_TOKEN, self::UPWORK_REFRESH, self::UPWORK_CLIENT_SECRET] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        Http::assertNothingSent();
    }
}
