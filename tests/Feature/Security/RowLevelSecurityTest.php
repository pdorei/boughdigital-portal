<?php

namespace Tests\Feature\Security;

use App\Contracts\RunsInWorkspace;
use App\Contracts\RunsOnPlatform;
use App\Models\Client;
use App\Models\ClientCommercial;
use App\Models\InboxMessage;
use App\Models\Invoice;
use App\Models\Task;
use App\Models\UpworkCategory;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Security\RowLevelSecurity;
use App\Support\Tenancy\DatabaseContext;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Asks PostgreSQL directly, with no help from Laravel's scopes or policies. */
class RowLevelSecurityTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected static function restricted(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! DB::scalar('select exists (select 1 from pg_roles where rolname = ?)', [config('database.rls_role')])) {
            $this->markTestSkipped('The limited database role does not exist here. See docs/postgresql-rls.md.');
        }
        if (! DB::scalar('select exists (select 1 from pg_policies where schemaname = current_schema())')) {
            $this->installPolicies();
        }
        $this->setUpPortal();
        $this->otherAccount = $this->client($this->space, 'second-account');
        ClientCommercial::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 900, 'margin_percent' => 35]);
        $this->lead();
    }

    private Client $otherAccount;

    private function seenBy(User|string|null $who, Closure $work, ?Workspace $in = null): mixed
    {
        Auth::forgetGuards();
        $user = is_string($who) ? $this->people[$who] : $who;
        if ($user) {
            Auth::setUser($user);
        }
        app()->forgetScopedInstances();
        if ($in ??= $user ? $this->space : null) {
            app(TenantContext::class)->setWorkspace($in);
        }

        return $this->asPortalRole($work);
    }

    public function test_the_portal_role_is_limited_and_every_table_has_a_rule(): void
    {
        $this->assertSame([], $this->asPortalRole(fn () => RowLevelSecurity::problems(DB::connection())));
        $role = $this->asPortalRole(fn () => DB::selectOne('select current_user as name, rolsuper, rolbypassrls, rolcreaterole, rolcreatedb from pg_roles where rolname = current_user'));
        $this->assertSame([config('database.rls_role'), false, false, false, false], [$role->name, $role->rolsuper, $role->rolbypassrls, $role->rolcreaterole, $role->rolcreatedb]);
        // The same checks notice an owner, whom the policies would not apply to.
        $this->assertNotSame([], RowLevelSecurity::problems(DB::connection()));
    }

    public function test_without_a_context_nothing_is_visible(): void
    {
        $this->seenBy(null, function (): void {
            foreach (['clients', 'leads', 'client_commercials', 'workspace_user', 'user_client_access', 'activity_log'] as $table) {
                $this->assertSame(0, DB::table($table)->count(), $table);
            }
        });
    }

    #[DataProvider('visibility')]
    public function test_each_role_sees_only_its_rows(string $role, array $clients, int $prices, int $leads): void
    {
        $this->seenBy($role, function () use ($role, $clients, $prices, $leads): void {
            $this->assertEqualsCanonicalizing($clients, Client::query()->pluck('slug')->all(), "$role clients");
            $this->assertSame($prices, DB::table('client_commercials')->count(), "$role prices");
            $this->assertSame($leads, DB::table('leads')->count(), "$role leads");
        });
    }

    public static function visibility(): array
    {
        return [
            ['owner', ['acorn-legal', 'second-account', 'foreign-client'], 1, 1],
            ['admin', ['acorn-legal', 'second-account'], 1, 1],
            ['sales', [], 0, 1],
            ['team_leader', ['acorn-legal'], 0, 0],
            ['writer', ['acorn-legal'], 0, 0],
            ['va', ['acorn-legal'], 0, 0],
            ['client', ['acorn-legal'], 0, 0],
        ];
    }

    public function test_the_url_workspace_does_not_open_a_workspace_without_membership(): void
    {
        foreach (['admin', 'team_leader', 'client'] as $role) {
            $this->seenBy($role, fn () => $this->assertSame(0, DB::table('clients')->count(), $role), $this->other);
        }
    }

    public function test_a_deactivated_member_or_account_sees_nothing(): void
    {
        $this->people['admin']->memberships()->update(['is_active' => false]);
        $this->seenBy('admin', fn () => $this->assertSame(0, DB::table('clients')->count()));
        $this->people['owner']->forceFill(['is_active' => false])->save();
        $this->seenBy('owner', fn () => $this->assertSame(0, DB::table('clients')->count()));
    }

    public function test_one_person_with_two_roles_is_judged_by_the_open_workspace(): void
    {
        $admin = $this->people['admin'];
        $admin->memberships()->create(['workspace_id' => $this->other->id, 'role' => 'writer', 'is_active' => true]);
        $this->seenBy($admin, fn () => $this->assertSame(2, DB::table('clients')->count()));
        $this->seenBy($admin, fn () => $this->assertSame(0, DB::table('clients')->count()), $this->other);
        // Both memberships stay visible, because the switcher needs them.
        $this->seenBy($admin, fn () => $this->assertSame(2, DB::table('workspace_user')->where('user_id', $admin->id)->count()));
    }

    public function test_writing_into_another_workspace_or_client_is_refused(): void
    {
        $row = fn (Workspace $workspace, Client $client) => ['workspace_id' => $workspace->id, 'client_id' => $client->id, 'title' => 'Planted', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()];
        $this->refused('admin', fn () => DB::table('articles')->insert($row($this->other, $this->foreign)));
        $this->refused('writer', fn () => DB::table('articles')->insert($row($this->space, $this->otherAccount)));
        $this->refused('team_leader', fn () => DB::table('clients')->where('id', $this->account->id)->update(['workspace_id' => $this->other->id]));
        $this->seenBy('admin', fn () => $this->assertSame(0, DB::table('clients')->where('id', $this->foreign->id)->update(['name' => 'Taken'])));
        $this->seenBy('admin', fn () => $this->assertSame(0, DB::table('clients')->where('id', $this->foreign->id)->delete()));
    }

    public function test_nobody_can_raise_their_own_access(): void
    {
        $grant = ['workspace_id' => $this->space->id, 'user_id' => $this->people['writer']->id, 'client_id' => $this->otherAccount->id];
        $this->refused('writer', fn () => DB::table('user_client_access')->insert($grant));
        $this->refused('writer', fn () => DB::table('workspace_user')->insert(['workspace_id' => $this->other->id, 'user_id' => $this->people['writer']->id, 'role' => 'admin', 'is_active' => true]));
        $this->seenBy('writer', fn () => $this->assertSame(0, DB::table('workspace_user')->where('user_id', $this->people['writer']->id)->update(['role' => 'admin'])));
        $this->refused('admin', fn () => DB::table('role_permissions')->insert(['role' => 'admin', 'permission' => 'money.payments.approve']));
    }

    public function test_the_portal_role_cannot_change_the_schema_or_the_policies(): void
    {
        foreach (['alter table clients disable row level security', 'drop policy portal_read on clients', 'truncate clients', 'create table sneaky (id int)', 'drop trigger outbox_requires_approval on outbox_messages', 'set role mac'] as $statement) {
            $this->refused('admin', fn () => DB::statement($statement));
        }
    }

    public function test_money_follows_the_permission_and_clients_never_see_internal_rows(): void
    {
        Invoice::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'number' => 'T-1', 'issue_date' => '2026-03-01', 'due_date' => '2026-03-08', 'currency' => 'AUD', 'gst' => true, 'subtotal' => 1, 'gst_amount' => 0.1, 'total' => 1.1, 'status' => 'draft']);
        $piece = $this->piece();
        $piece->comments()->create(['workspace_id' => $this->space->id, 'user_id' => $this->people['writer']->id, 'body' => 'internal']);
        Task::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => 'Internal', 'status' => 'backlog', 'priority' => 'normal']);
        InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'channel' => 'email', 'from_name' => 'X', 'body' => 'x', 'received_at' => now()]);
        $this->seenBy('admin', fn () => $this->assertSame(1, DB::table('invoices')->count()));
        DB::table('role_permissions')->where(['role' => 'admin', 'permission' => 'money.invoices.view'])->delete();
        $this->seenBy('admin', fn () => $this->assertSame(0, DB::table('invoices')->count()));
        $this->seenBy('client', function (): void {
            $this->assertSame(1, DB::table('articles')->count());
            foreach (['article_comments', 'tasks', 'inbox_messages', 'invoices', 'client_contacts', 'writer_profiles', 'policies'] as $table) {
                $this->assertSame(0, DB::table($table)->count(), $table);
            }
        });
    }

    public function test_work_without_a_person_is_limited_to_one_workspace(): void
    {
        $this->seenBy(null, function (): void {
            DatabaseContext::forWorkspace($this->space, fn () => $this->assertSame(2, DB::table('clients')->count()));
            DatabaseContext::forWorkspace($this->other, fn () => $this->assertSame(1, DB::table('clients')->count()));
            DatabaseContext::forPlatform(function (): void {
                $this->assertSame(0, DB::table('clients')->count());
                $this->assertSame(UpworkCategory::query()->count(), DB::table('upwork_categories')->count());
                $this->assertGreaterThan(0, DB::table('upwork_categories')->count());
            });
            $this->assertSame(0, DB::table('clients')->count(), 'the context ends with the work');
        });
        $this->seenBy('admin', fn () => $this->assertSame(0, DB::table('upwork_categories')->count()));
    }

    public function test_the_context_follows_savepoints_and_never_survives_a_transaction(): void
    {
        $this->seenBy('admin', function (): void {
            DB::transaction(function (): void {
                rescue(fn () => DB::transaction(function (): void {
                    DatabaseContext::forWorkspace($this->other, fn () => $this->assertSame(1, DB::table('clients')->count()));
                    throw new RuntimeException('undo');
                }), report: false);
                $this->assertSame(2, DB::table('clients')->count());
            });
        });
        // A second, really restricted sign-in on one connection that is used again and again.
        config(['database.connections.reused' => [...config('database.connections.pgsql'), 'url' => null, 'username' => config('database.rls_role'), 'password' => env('DB_RLS_TEST_PASSWORD', '')]]);
        $reused = DB::connection('reused');
        $setting = fn () => $reused->getPdo()->query("select coalesce(current_setting('app.workspace_id', true), '') || coalesce(current_setting('app.user_id', true), '')")->fetchColumn();
        foreach ([$this->space, $this->other, $this->space] as $workspace) {
            DatabaseContext::forWorkspace($workspace, fn () => $this->assertSame((string) $workspace->id, $reused->scalar("select current_setting('app.workspace_id')")));
            $this->assertSame('', $setting(), 'nothing is left on the connection');
        }
        try {
            DatabaseContext::forWorkspace($this->space, fn () => $reused->select('select 1/0'));
        } catch (\Throwable) {
        }
        $this->assertSame('', $setting(), 'nor after an error');
        $this->assertSame(config('database.rls_role'), $reused->scalar('select session_user'));
        $reused->disconnect();
    }

    public function test_a_real_queue_worker_gives_each_job_its_own_workspace(): void
    {
        config(['queue.default' => 'database']);
        Cache::forget('rls-jobs');
        Queue::connection('database')->push(new CountsClients($this->space->id, 'a'));
        Queue::connection('database')->push(new CountsClients($this->other->id, 'b'));
        Queue::connection('database')->push(new CountsClients($this->other->id, 'c', fail: true));
        Queue::connection('database')->push(new CountsPlatformRows);
        Queue::connection('database')->push(new NamesNoWorkspace);
        $this->seenBy(null, function (): void {
            $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0])->run();
            $this->assertSame(['', null, null], app(DatabaseContext::class)->current());
        });
        $this->assertSame(['a' => 2, 'b' => 1, 'c failed' => 1, 'platform' => 0, 'none' => 0], Cache::get('rls-jobs'));
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    private function refused(string $role, Closure $work): void
    {
        try {
            $this->seenBy($role, fn () => DB::transaction($work));
        } catch (PDOException $exception) {
            $this->assertSame('42501', $exception->getCode(), $exception->getMessage());

            return;
        }
        $this->fail("$role was not refused.");
    }
}

abstract class Recorded implements ShouldQueue
{
    use Queueable;

    protected function record(string $name): void
    {
        Cache::put('rls-jobs', [...Cache::get('rls-jobs', []), $name => DB::table('clients')->count()]);
    }
}

class CountsClients extends Recorded implements RunsInWorkspace
{
    public function __construct(public int $workspace, public string $name, public bool $fail = false) {}

    public function workspaceId(): int
    {
        return $this->workspace;
    }

    public function handle(): void
    {
        $this->fail ? throw new RuntimeException('expected') : $this->record($this->name);
    }

    public function failed(): void
    {
        $this->record("$this->name failed");
    }
}

class CountsPlatformRows extends Recorded implements RunsOnPlatform
{
    public function handle(): void
    {
        $this->record('platform');
    }
}

class NamesNoWorkspace extends Recorded
{
    public function handle(): void
    {
        $this->record('none');
    }
}
