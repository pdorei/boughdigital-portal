<?php

namespace Tests\Feature\Runtime;

use App\Events\PortalChanged;
use App\Services\Realtime\RealtimeSignals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class RealtimeTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => '1', 'broadcasting.connections.reverb.options.host' => '127.0.0.1', 'broadcasting.connections.reverb.public' => ['host' => 'live.example', 'port' => 443, 'scheme' => 'https']]);
        require base_path('routes/channels.php');
    }

    private function subscribe(?string $role, string $channel): int
    {
        Auth::forgetGuards();

        return ($role ? $this->as($role) : $this)->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => "private-$channel"])->status();
    }

    public function test_each_role_may_listen_only_to_what_it_may_open(): void
    {
        $space = "workspace.{$this->space->id}";
        $allowed = [
            'tasks' => ['owner', 'admin', 'team_leader', 'writer', 'va'],
            'delivery' => ['owner', 'admin', 'team_leader', 'writer', 'va'],
            'inbox' => ['owner', 'admin', 'team_leader', 'sales'],
            'outbox' => ['owner', 'admin', 'team_leader'],
            'sales' => ['owner', 'admin', 'sales'],
            "client.{$this->account->id}" => ['owner', 'admin', 'team_leader', 'writer', 'va', 'client'],
            'made_up' => [],
        ];
        foreach ($allowed as $topic => $roles) {
            foreach (array_keys($this->people) as $role) {
                $this->assertSame(in_array($role, $roles, true) ? 200 : 403, $this->subscribe($role, "$space.$topic"), "$role on $topic");
            }
        }
    }

    public function test_other_people_workspaces_and_clients_are_refused(): void
    {
        $second = $this->client($this->space, 'second-account');
        foreach (['admin', 'team_leader', 'writer', 'client'] as $role) {
            $this->assertSame(200, $this->subscribe($role, 'user.'.$this->people[$role]->id));
            $this->assertSame(403, $this->subscribe($role, 'user.'.$this->people['owner']->id), $role);
            $this->assertSame(403, $this->subscribe($role, "workspace.{$this->other->id}.tasks"), $role);
            $this->assertSame(403, $this->subscribe($role, "workspace.{$this->other->id}.client.{$this->foreign->id}"), $role);
            // A client of one workspace cannot be reached through the name of another.
            $this->assertSame(403, $this->subscribe($role, "workspace.{$this->space->id}.client.{$this->foreign->id}"), $role);
            $this->assertSame(403, $this->subscribe($role, 'platform.upwork'), $role);
        }
        foreach (['team_leader', 'writer', 'client'] as $role) {
            $this->assertSame(403, $this->subscribe($role, "workspace.{$this->space->id}.client.$second->id"), $role);
        }
        $this->assertSame(200, $this->subscribe('owner', 'platform.upwork'));
        $this->assertSame(401, $this->subscribe(null, "workspace.{$this->space->id}.tasks"));
        $this->people['writer']->memberships()->update(['is_active' => false]);
        $this->assertSame(403, $this->subscribe('writer', "workspace.{$this->space->id}.tasks"));
    }

    public function test_an_admin_without_two_factor_cannot_listen(): void
    {
        config(['portal.require_two_factor' => true]);
        $this->assertSame(403, $this->subscribe('admin', "workspace.{$this->space->id}.tasks"));
    }

    /** @return list<string> */
    private function announced(\Closure $work): array
    {
        app(RealtimeSignals::class)->flush();
        Event::fake([PortalChanged::class]);
        $work();
        app(RealtimeSignals::class)->flush();
        $events = Event::dispatched(PortalChanged::class)->map(fn ($call) => $call[0]);
        $events->each(fn (PortalChanged $event) => $this->assertSame([], $event->broadcastWith()));

        return $events->flatMap->channels->unique()->sort()->values()->all();
    }

    public function test_changes_are_announced_without_any_content(): void
    {
        $space = "workspace.{$this->space->id}";
        $client = "$space.client.{$this->account->id}";
        $piece = $this->piece();
        $channels = $this->announced(fn () => $this->as('writer')->postJson($this->url("delivery/articles/$piece->id/actions/submit"))->assertOk());
        $this->assertContains("$space.delivery", $channels);
        $this->assertContains($client, $channels);
        $this->assertContains("user.{$this->people['team_leader']->id}", $channels);
        $this->assertNotContains('user.'.$this->people['client']->id, $channels);

        // Staff work the client does not see stays unannounced to the client.
        $this->assertNotContains($client, $this->announced(fn () => $piece->comments()->create(['workspace_id' => $this->space->id, 'user_id' => $this->people['writer']->id, 'body' => 'internal'])));
        $this->assertNotContains($client, $this->announced(fn () => $this->as('admin')->postJson($this->url('tasks'), ['title' => 'Internal', 'client_id' => $this->account->id])->assertCreated()));
        $this->assertSame(["$space.sales"], $this->announced(fn () => $this->lead()));
    }

    public function test_an_undone_change_is_not_announced(): void
    {
        $this->assertSame([], $this->announced(fn () => rescue(fn () => DB::transaction(function (): void {
            $this->lead();
            throw new \RuntimeException('undo');
        }), report: false)));
    }

    public function test_the_portal_works_when_the_realtime_server_is_down(): void
    {
        config(['broadcasting.connections.reverb.options.port' => 1]);
        $this->as('admin')->postJson($this->url('tasks'), ['title' => 'Still saved', 'client_id' => $this->account->id])->assertCreated();
        app(RealtimeSignals::class)->flush();
        $this->assertDatabaseHas('tasks', ['title' => 'Still saved']);
    }

    public function test_pages_learn_where_to_connect_but_never_the_secret(): void
    {
        $response = $this->as('admin')->get('/bough/dashboard')->assertOk()->assertDontSee('test-secret');
        $this->assertSame(['key' => 'test-key', 'host' => 'live.example', 'port' => 443, 'secure' => true], $response->viewData('boughPayload')['realtime']);
        $this->as('client')->get('/bough/dashboard')->assertOk()->assertDontSee('test-secret');
        config(['broadcasting.default' => 'log']);
        $this->assertNull($this->as('admin')->get('/bough/dashboard')->viewData('boughPayload')['realtime']);
        $this->as('admin')->getJson($this->url('dashboard'))->assertOk()->assertJsonStructure(['data' => ['waiting', 'stats' => ['clients', 'open_tasks', 'my_open_tasks', 'documents']]]);
        foreach (['sales', 'client'] as $role) {
            $this->as($role)->getJson($this->url('dashboard'))->assertForbidden();
        }
    }
}
