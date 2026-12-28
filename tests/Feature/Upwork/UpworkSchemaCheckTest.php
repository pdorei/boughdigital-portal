<?php

namespace Tests\Feature\Upwork;

use App\Models\PlatformIntegration;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkBudgetExceededException;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use App\Services\Upwork\UpworkApiBudget;
use App\Services\Upwork\UpworkSchemaCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesUpworkSchema;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * The schema check against a fake Upwork that refuses repeated introspection
 * fields, as the live API does.
 */
class UpworkSchemaCheckTest extends TestCase
{
    use FakesUpworkSchema;
    use RefreshDatabase;
    use UpworkFixtures;

    private const BAD_FAITH = 'This request is not asking for introspection in good faith - __Type.inputFields is present too often!';

    protected function setUp(): void
    {
        parent::setUp();
        config(['upwork.driver' => 'graphql', 'upwork.schema_check.pause_ms' => 0]);
        Http::preventStrayRequests();
        $this->connectUpwork();
        $this->forgetSchemaCheck();
        $this->fakeUpworkSchema();
    }

    private function schema(): UpworkSchemaCheck
    {
        return app(UpworkSchemaCheck::class);
    }

    private function upwork(): PlatformIntegration
    {
        return PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
    }

    private function calls(): int
    {
        return app(UpworkApiBudget::class)->usage()['by_kind']['schema_check'] ?? 0;
    }

    private function renewToken(): void
    {
        $this->upwork()->forceFill(['credentials' => [...$this->upwork()->credentials, 'expires_at' => now()->addHour()->getTimestamp()]])->save();
    }

    /** @return array<string, mixed> */
    private function group(string $name): array
    {
        return $this->upwork()->setting("schema_check.groups.$name");
    }

    public function test_the_fake_refuses_the_old_combined_request_with_upworks_own_error(): void
    {
        $this->expectException(UpworkApiException::class);
        $this->expectExceptionMessage(self::BAD_FAITH);

        // The shape the check had before: several types in one request, each with both lists.
        app(GraphqlUpworkClient::class)->post('query schemaCheck { t0: __type(name: "Money") { name fields { name } inputFields { name } } t1: __type(name: "Pagination") { name fields { name } inputFields { name } } }', [], 'schema_check');
    }

    public function test_the_check_passes_upworks_good_faith_rule(): void
    {
        $result = $this->schema()->check();

        $this->assertNull($result['error']);
        foreach (['discovery', 'apply', 'connects'] as $group) {
            $this->assertTrue($result['groups'][$group]['ok'], $group);
            $this->assertNull($this->schema()->storedLockReason($group));
        }
        Http::assertNotSent(fn (Request $request) => preg_match_all('/\b(fields|inputFields)\b/', $request['query']) !== 1 || substr_count($request['query'], '__type') !== 1);
    }

    public function test_every_type_is_asked_once_counted_and_kept_for_24_hours(): void
    {
        $this->schema()->check();

        $this->assertCount(28, $this->askedTypes);
        $this->assertSame($this->askedTypes, array_values(array_unique($this->askedTypes)));
        $this->assertSame(28, $this->calls());

        $this->schema()->check();
        $this->travel(23)->hours();
        $this->assertNull($this->schema()->lockReason('discovery'));
        Http::assertSentCount(28);

        $this->travel(61)->minutes();
        $this->assertNotNull($this->schema()->storedLockReason('discovery'));
    }

    public function test_an_expired_group_asks_only_its_own_types_again(): void
    {
        $this->schema()->check();
        $this->travel(25)->hours();
        $this->renewToken();
        $this->askedTypes = [];

        $this->assertNull($this->schema()->lockReason('apply'));

        $this->assertCount(9, $this->askedTypes);
        $this->assertNotNull($this->schema()->storedLockReason('discovery'));
    }

    public function test_there_is_a_pause_between_two_requests(): void
    {
        config(['upwork.schema_check.pause_ms' => 300]);
        Sleep::fake();

        $this->schema()->check(['connects']);

        Sleep::assertSequence([Sleep::for(300)->milliseconds()]);
    }

    public function test_a_missing_field_is_named_and_locks_only_its_group(): void
    {
        $this->droppedFields = ['CreateJobProposalInput.coverLetter'];
        $this->schema()->check();

        $this->assertNull($this->schema()->storedLockReason('discovery'));
        $this->assertSame('missing', $this->group('apply')['state']);
        $this->assertSame(['CreateJobProposalInput.coverLetter'], $this->group('apply')['missing']);
        $this->assertStringContainsString('missing CreateJobProposalInput.coverLetter', $this->schema()->storedLockReason('apply'));

        // Known to be missing, so using the feature does not ask again. A person who presses the button asks for that type alone.
        $this->schema()->lockReason('apply');
        $this->assertSame(28, $this->calls());
        $this->droppedFields = [];
        $this->schema()->check();
        $this->assertSame(29, $this->calls());
        $this->assertNull($this->schema()->storedLockReason('apply'));
        $this->assertNull($this->upwork()->last_error);
    }

    public function test_a_type_that_does_not_exist_is_missing(): void
    {
        $this->typeAnswers['Money'] = fn () => Http::response(['data' => ['__type' => null]]);
        $this->schema()->check(['discovery']);

        $this->assertSame('missing', $this->group('discovery')['state']);
        $this->assertSame(['Money (the whole type)'], $this->group('discovery')['missing']);
    }

    public function test_a_refused_apply_type_is_not_called_missing_and_leaves_discovery_open(): void
    {
        $this->typeAnswers['CreateProposalQuestion'] = fn () => $this->badFaith('__Type.inputFields');

        $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/schema-check')->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('data.upwork.schema_check.groups.discovery.state', 'passed')
            ->assertJsonPath('data.upwork.schema_check.groups.connects.state', 'passed')
            ->assertJsonPath('data.upwork.schema_check.groups.apply.state', 'unchecked')
            ->assertJsonPath('data.upwork.schema_check.groups.apply.missing', [])
            ->assertJsonPath('data.upwork.schema_check.groups.apply.failed_type', 'CreateProposalQuestion')
            ->assertJsonPath('data.upwork.schema_check.groups.apply.problem', 'Upwork API error: '.self::BAD_FAITH)
            ->assertJsonPath('data.upwork.schema_check.groups.apply.next_step', 'Press Check schema again. If the same type fails again, send this message to the developer.')
            ->assertJsonMissingPath('data.upwork.schema_check.types');

        $this->assertStringContainsString('could not be checked (type CreateProposalQuestion)', $this->schema()->storedLockReason('apply'));
    }

    public function test_a_refused_permission_for_apply_leaves_discovery_open(): void
    {
        $this->typeAnswers['Mutation'] = fn () => Http::response('Forbidden', 403);
        $this->schema()->check();

        $this->assertNull($this->schema()->storedLockReason('discovery'));
        $this->assertStringContainsString('Upwork API Center', $this->group('apply')['next_step']);
        $this->assertTrue($this->upwork()->isConnected());
    }

    public function test_a_rate_limit_stops_the_check_and_a_retry_goes_on_from_there(): void
    {
        $this->typeAnswers['Money'] = fn () => Http::response(['message' => 'Too many requests'], 429);
        try {
            $this->schema()->check();
            $this->fail('A rate limit must stop the check.');
        } catch (UpworkRateLimitedException) {
        }

        $done = count($this->askedTypes) - 1;
        $this->assertSame($done + 1, $this->calls());
        $this->assertSame('unchecked', $this->group('discovery')['state']);
        $this->assertSame('Money', $this->group('discovery')['failed_type']);
        $this->assertSame($done, $this->group('discovery')['checked']);
        $this->assertNull($this->group('apply')['failed_type'], 'No request was made for this group.');
        $this->assertStringContainsString('stopped before this part', $this->group('apply')['problem']);

        // Nothing is sent while the limit lasts.
        try {
            $this->schema()->check();
        } catch (UpworkRateLimitedException) {
        }
        Http::assertSentCount($done + 1);

        $this->travel(61)->minutes();
        $this->renewToken();
        $this->typeAnswers = [];
        $this->schema()->check();

        $this->assertSame(28 + 1, $this->calls(), 'Only the refused type is asked twice.');
        $this->assertNull($this->schema()->storedLockReason('discovery'));
        $this->assertNull($this->schema()->storedLockReason('apply'));
    }

    public function test_a_timeout_stops_after_one_wait_and_a_retry_goes_on(): void
    {
        $this->typeAnswers['PageInfo'] = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
        $this->schema()->check();

        $this->assertCount(4, $this->askedTypes);
        $this->assertSame('PageInfo', $this->group('discovery')['failed_type']);
        $this->assertStringContainsString('Could not reach', $this->group('discovery')['problem']);
        $this->assertSame('unchecked', $this->group('apply')['state']);
        $this->assertStringContainsString('could not be checked', $this->upwork()->last_error);

        $this->typeAnswers = [];
        $this->assertNull($this->schema()->lockReason('discovery'));
        $this->assertSame(1, array_count_values($this->askedTypes)['Query']);
        $this->assertSame(2, array_count_values($this->askedTypes)['PageInfo']);
    }

    public function test_a_partial_answer_is_never_accepted(): void
    {
        $answers = [
            'data and an error' => fn () => Http::response(['data' => ['__type' => $this->typeNode('Money')], 'errors' => [['message' => 'Timed out on part of the answer']]]),
            'no list' => fn () => Http::response(['data' => ['__type' => ['name' => 'Money', 'fields' => null]]]),
            'no type' => fn () => Http::response(['data' => ['other' => null]]),
            'no JSON' => fn () => Http::response('<html></html>'),
            'a server error' => fn () => Http::response('', 502),
        ];
        foreach ($answers as $case => $answer) {
            $this->typeAnswers['Money'] = $answer;
            $this->schema()->check(['discovery']);
            $this->assertSame('unchecked', $this->group('discovery')['state'], $case);
            $this->assertSame([], $this->group('discovery')['missing'], $case);
            $this->assertSame('Money', $this->group('discovery')['failed_type'], $case);
            $this->assertNotNull($this->schema()->storedLockReason('discovery'), $case);
        }

        $this->typeAnswers = [];
        $this->assertNull($this->schema()->lockReason('discovery'));
        $this->assertSame(1, array_count_values($this->askedTypes)['Query']);
    }

    public function test_a_check_out_of_time_keeps_its_progress(): void
    {
        $this->schema()->check(['discovery'], 0);
        $this->assertCount(1, $this->askedTypes);
        $this->assertSame([1, 20, null], [$this->group('discovery')['checked'], $this->group('discovery')['total'], $this->group('discovery')['failed_type']]);
        $this->assertNotNull($this->schema()->storedLockReason('discovery'));

        $this->schema()->check(['discovery'], 0);
        $this->assertCount(2, array_unique($this->askedTypes));
        $this->schema()->check();
        $this->assertCount(28, $this->askedTypes);
        $this->assertNull($this->schema()->storedLockReason('discovery'));
    }

    public function test_the_daily_budget_stops_the_check(): void
    {
        DB::table('upwork_api_usage')->insert(['day' => now(config('upwork.timezone'))->toDateString(), 'calls' => 498, 'discovery_calls' => 0, 'created_at' => now(), 'updated_at' => now()]);
        try {
            $this->schema()->check();
            $this->fail('The budget must stop the check.');
        } catch (UpworkBudgetExceededException) {
        }

        $this->assertCount(2, $this->askedTypes);
        $this->assertSame('unchecked', $this->group('discovery')['state']);
        $this->assertStringContainsString('tomorrow', $this->group('discovery')['next_step']);
    }

    public function test_a_refused_sign_in_stops_the_check(): void
    {
        $this->typeAnswers['Query'] = fn () => Http::response('', 401);
        try {
            $this->schema()->check();
            $this->fail('A refused sign-in must stop the check.');
        } catch (UpworkAuthenticationException) {
        }

        $this->assertCount(1, $this->askedTypes);
        $this->assertStringContainsString('Connect Upwork again', $this->group('discovery')['next_step']);
    }

    public function test_the_failed_result_of_the_old_check_is_replaced(): void
    {
        $old = ['checked_at' => now()->toISOString(), 'error' => 'Upwork did not answer the schema check: '.self::BAD_FAITH,
            'groups' => ['discovery' => ['ok' => false, 'missing' => []], 'apply' => ['ok' => false, 'missing' => []]]];
        $this->upwork()->forceFill(['settings' => [...$this->upwork()->settings, 'schema_check' => $old], 'last_error' => 'Schema check: discovery and apply locked. '.$old['error']])->save();

        $this->assertNotNull($this->schema()->storedLockReason('discovery'));
        $this->assertNull($this->schema()->lockReason('discovery'));
        $this->assertNotNull($this->schema()->storedLockReason('apply'));
        $this->assertNull($this->upwork()->last_error);
    }

    public function test_the_other_groups_ask_input_types_for_the_right_list(): void
    {
        config(['upwork.reads' => ['messages' => true, 'outcomes' => true, 'contracts' => true]]);

        $result = $this->schema()->check();

        $this->assertCount(6, $result['groups']);
        $this->assertSame([], array_filter($result['groups'], fn (array $group) => ! $group['ok']));
    }
}
