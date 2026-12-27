<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Walks through every registered route, so a new one that forgets its protection fails here. */
class HostileRequestsTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const HARMLESS = "x' OR 1=1; --\"<script>alert(1)</script>";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    /** @return list<array{string, string}> method and address of each route of the portal that starts with the prefix */
    private function routes(string $prefix, string $workspace, ?callable $only = null): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RegisteredRoute $route) => str_starts_with($route->uri(), $prefix) && in_array('auth', $route->gatherMiddleware(), true) && (! $only || $only($route)))
            ->map(function (RegisteredRoute $route) use ($workspace) {
                $values = ['workspace' => str_starts_with($route->uri(), 'admin') ? $this->space->id : $workspace, 'client' => $this->foreign->id, 'action' => 'submit', 'uuid' => (string) Str::uuid()];
                // The first word of a list like "issue|void" is a real choice, so the address is reached.
                $value = fn (string $name) => preg_match('/^\w+(?=\|)/', $route->wheres[$name] ?? '', $word) ? $word[0] : $values[$name] ?? 999999;

                return [$route->methods()[0], '/'.preg_replace_callback('/\{(\w+)(?::\w+)?\??\}/', fn (array $match) => (string) $value($match[1]), $route->uri())];
            })
            ->values()->all();
    }

    /** @param  list<int>  $allowed */
    private function assertAllRefused(array $routes, array $allowed): void
    {
        $this->assertNotEmpty($routes);
        $open = [];
        foreach ($routes as [$method, $address]) {
            $status = $this->json($method, $address)->status();
            if (! in_array($status, $allowed, true)) {
                $open[] = "$method $address: $status";
            }
        }
        $this->assertSame([], $open);
    }

    public static function roles(): array
    {
        return collect(UserRole::workspaceRoles())->mapWithKeys(fn (UserRole $role) => [$role->value => [$role->value]])->all();
    }

    public function test_every_page_and_action_asks_a_visitor_to_sign_in(): void
    {
        $this->assertAllRefused([...$this->routes('{workspace}', 'bough'), ...$this->routes('admin', 'bough')], [401]);
    }

    public function test_text_where_an_address_holds_a_number_is_not_found(): void
    {
        $this->as('owner')->getJson('/admin/api/workspaces/bough')->assertNotFound();
    }

    public function test_an_impossible_number_in_an_address_is_not_found(): void
    {
        $this->as('owner')->get('/admin/users/99999999999999999999999')->assertNotFound();
    }

    #[DataProvider('roles')]
    public function test_no_role_reaches_any_address_of_another_workspace_or_the_platform(string $role): void
    {
        $this->withoutMiddleware(ThrottleRequests::class)->as($role);
        $this->assertAllRefused($this->routes('{workspace}', 'elsewhere'), [403, 404]);
        // One profile page exists for everybody and holds only the own account.
        $this->assertAllRefused($this->routes('admin', 'bough', fn (RegisteredRoute $route) => ! preg_match('#^admin/(profile|password)#', $route->uri())), [403, 404]);
    }

    public function test_an_admin_cannot_name_a_client_of_another_workspace_anywhere(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class)->as('admin');
        $this->assertAllRefused($this->routes('{workspace}/api', 'bough', fn (RegisteredRoute $route) => str_contains($route->uri(), '{client')), [403, 404]);
    }

    public function test_hostile_filters_are_values_and_never_part_of_a_query(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class)->as('admin');
        $filters = http_build_query(array_fill_keys(['search', 'q', 'status', 'type', 'sort', 'direction', 'client', 'client_id', 'stage', 'role', 'from', 'to', 'month', 'page', 'per_page', 'category', 'owner', 'view', 'tab', 'country', 'industry', 'topic', 'source', 'person', 'writer', 'date'], self::HARMLESS));
        $broken = [];
        foreach ($this->routes('{workspace}/api', 'bough', fn (RegisteredRoute $route) => $route->methods()[0] === 'GET' && substr_count($route->uri(), '{') === 1) as [, $address]) {
            $status = $this->getJson("$address?$filters")->status();
            if ($status >= 500) {
                $broken[] = "$address: $status";
            }
        }
        $this->assertSame([], $broken);
        $this->assertSame(1, Client::query()->where('workspace_id', $this->space->id)->count());
    }

    public function test_fields_nobody_asked_for_are_not_saved(): void
    {
        $writer = $this->people['writer'];
        $this->as('writer')->post('/bough/profile', ['name' => 'New name', 'email' => $writer->email, 'role' => 'super_admin', 'workspace_id' => $this->other->id, 'is_active' => false, 'two_factor_secret' => 'x', 'password' => 'changed-it-1!']);
        $before = $writer->password;
        $writer->refresh();
        $this->assertSame(['New name', $before, true], [$writer->name, $writer->password, $writer->is_active]);
        $this->assertFalse($writer->isSuperAdmin());

        $this->as('admin')->postJson($this->url('clients'), ['name' => 'Fresh client', 'status' => 'active', 'workspace_id' => $this->other->id, 'created_by' => 1, 'google_folder_id' => 'stolen'])->assertSuccessful();
        $client = Client::query()->withoutGlobalScopes()->where('name', 'Fresh client')->sole();
        $this->assertSame([$this->space->id, null], [$client->workspace_id, $client->google_folder_id]);

        $this->as('admin')->postJson($this->url('tasks'), ['title' => 'Task', 'status' => 'backlog', 'priority' => 'normal', 'workspace_id' => $this->other->id, 'created_by' => $writer->id, 'source' => 'forged'])->assertSuccessful();
        $task = Task::query()->withoutGlobalScopes()->latest('id')->first();
        $this->assertSame([$this->space->id, $this->people['admin']->id], [$task->workspace_id, $task->created_by]);

        $lead = $this->lead();
        $this->as('sales')->patchJson($this->url("sales/leads/$lead->id"), ['company' => 'Changed', 'workspace_id' => $this->other->id, 'client_id' => $this->foreign->id, 'won_at' => now()]);
        $lead = Lead::query()->withoutGlobalScopes()->find($lead->id);
        $this->assertSame([$this->space->id, null, null], [$lead->workspace_id, $lead->client_id, $lead->won_at]);
    }

    public function test_a_form_from_another_site_is_refused(): void
    {
        // Laravel skips this check while testing, so the request says it is not a test.
        $this->app['env'] = 'local';
        $this->as('admin')->post('/bough/api/clients', ['name' => 'Forged', 'status' => 'active'])->assertStatus(419);
        $this->app['env'] = 'testing';
        $this->assertDatabaseMissing('clients', ['name' => 'Forged']);
    }

    public function test_names_with_markup_stay_text_on_pages_made_by_the_server(): void
    {
        $this->account->update(['name' => '</script><script>alert(1)</script>']);
        $page = $this->as('admin')->get("/bough/clients/{$this->account->slug}")->assertOk()->getContent();
        $this->assertStringNotContainsString('</script><script>alert(1)', $page);
    }

    public function test_guessing_the_current_password_is_stopped(): void
    {
        foreach (range(1, 6) as $try) {
            $this->as('writer')->post('/bough/password', ['current_password' => "guess-$try", 'password' => 'Another-one-1!', 'password_confirmation' => 'Another-one-1!'])->assertSessionHasErrors('current_password');
        }
        $this->as('writer')->post('/bough/password', ['current_password' => 'password', 'password' => 'Another-one-1!', 'password_confirmation' => 'Another-one-1!'])->assertStatus(429);
    }
}
