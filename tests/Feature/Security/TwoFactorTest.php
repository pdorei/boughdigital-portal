<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        config(['portal.require_two_factor' => true]);
        $this->travelTo(now()->startOfMinute());
    }

    private function code(User $user): string
    {
        // Each code works once, so every use moves to the next one.
        $this->travel(30)->seconds();

        return TwoFactorService::codeFor($user->refresh()->two_factor_secret, intdiv(now()->timestamp, 30));
    }

    private function login(User $user, bool $remember = false)
    {
        return $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember_me' => $remember ? '1' : null]);
    }

    private function signOut(): void
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->defaultCookies = [];
        $this->flushSession();
    }

    /** @return list<string> recovery codes */
    private function enrol(User $user): array
    {
        $this->signOut();
        $this->login($user);
        $this->postJson('/two-factor')->assertOk();
        $codes = $this->postJson('/two-factor/confirm', ['code' => $this->code($user)])->assertOk()->json('data.recovery_codes');
        $this->assertCount(8, $codes);

        return $codes;
    }

    private function graceFrom(string $role, $moment): User
    {
        $user = $this->people[$role];
        $user->forceFill(['two_factor_grace_from' => $moment])->save();

        return $user;
    }

    public function test_existing_admins_get_the_configured_days_and_are_reminded(): void
    {
        foreach (['admin' => '/bough/dashboard', 'owner' => '/admin/dashboard'] as $role => $page) {
            $user = $this->graceFrom($role, now());
            $this->signOut();
            $this->login($user)->assertRedirect($page);
            $this->assertSame(7, $this->reminder($page)['days']);
            $this->travel(6)->days();
            $this->assertSame(1, $this->reminder($page)['days']);
            config(['portal.two_factor_grace_days' => 3]);
            $this->get($page)->assertRedirect('/two-factor');
            config(['portal.two_factor_grace_days' => 7]);
            $this->travel(1)->days();
            $this->get($page)->assertRedirect('/two-factor');
            $this->travelBack();
        }
    }

    private function reminder(string $page): ?array
    {
        return $this->get($page)->assertOk()->viewData('boughPayload')['user']['two_factor_reminder'];
    }

    public function test_the_migration_gives_time_only_to_admins_who_are_already_here(): void
    {
        $migration = require database_path('migrations/2026_12_26_000600_add_two_factor_grace_to_users.php');
        $enrolled = User::factory()->create(['role' => 'super_admin', 'two_factor_confirmed_at' => now()]);
        $migration->down();
        $migration->up();
        foreach (['owner' => true, 'admin' => true, 'team_leader' => false, 'writer' => false, 'client' => false] as $role => $given) {
            $this->assertSame($given, $this->people[$role]->refresh()->two_factor_grace_from !== null, $role);
        }
        $this->assertNull($enrolled->refresh()->two_factor_grace_from);
    }

    public function test_after_the_time_is_up_only_setup_and_signing_out_stay_open(): void
    {
        $admin = $this->graceFrom('admin', now()->subDays(8));
        $this->login($admin);
        foreach (['/', '/bough/dashboard', '/bough/profile', '/bough/clients'] as $page) {
            $this->get($page)->assertRedirect('/two-factor');
        }
        foreach ([['GET', 'clients'], ['POST', 'clients'], ['GET', 'users']] as [$method, $path]) {
            $this->json($method, $this->url($path))->assertForbidden();
        }
        $token = $admin->createToken('mcp', ['mcp:use', 'workspace:'.$this->space->id])->plainTextToken;
        $this->signOut();
        $this->withToken($token)->postJson('/mcp/bough', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertForbidden()->assertSee('two-factor');
        $this->withoutToken();
        $this->signOut();
        $this->login($admin);
        $this->get('/two-factor')->assertOk()->assertViewHas('boughPayload', fn ($payload) => $payload['pageData']['blocked'] === true);
        $this->post('/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_a_new_admin_enrols_at_the_first_sign_in_and_then_gets_in(): void
    {
        $new = User::factory()->create();
        $new->workspaces()->attach($this->space, ['role' => 'admin', 'is_active' => true]);
        $this->login($new);
        $this->get('/bough/dashboard')->assertRedirect('/two-factor');
        $secret = $this->postJson('/two-factor')->assertOk()->json('data.secret');
        $this->assertStringNotContainsString($secret, json_encode(DB::table('users')->find($new->id)));
        $this->postJson('/two-factor/confirm', ['code' => '000000'])->assertUnprocessable();
        $this->get('/bough/dashboard')->assertRedirect('/two-factor');
        $this->postJson('/two-factor/confirm', ['code' => $this->code($new)])->assertOk();
        $this->get('/bough/dashboard')->assertOk();
        $this->signOut();
        $this->login($new)->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->post('/two-factor-challenge', ['code' => $this->code($new)])->assertRedirect('/bough/dashboard');
        $this->get('/bough/dashboard')->assertOk();
    }

    public function test_setting_it_up_later_asks_for_the_password_again(): void
    {
        $this->login($this->people['writer']);
        $this->travel(11)->minutes();
        $this->postJson('/two-factor')->assertUnprocessable();
        $this->postJson('/two-factor', ['password' => 'password'])->assertOk();
    }

    public function test_a_promotion_requires_it_at_once_and_losing_the_role_makes_it_optional(): void
    {
        $writer = $this->people['writer'];
        $this->login($writer);
        $this->get('/bough/dashboard')->assertOk();
        $writer->memberships()->update(['role' => 'admin']);
        Auth::forgetGuards();
        $this->get('/bough/dashboard')->assertRedirect('/two-factor');
        // An Admin role in any one active workspace counts for the whole account.
        $writer->memberships()->update(['role' => 'writer']);
        $writer->workspaces()->attach($this->other, ['role' => 'admin', 'is_active' => true]);
        Auth::forgetGuards();
        $this->get('/bough/dashboard')->assertRedirect('/two-factor');
        $this->enrol($writer);
        $this->deleteJson('/two-factor', ['password' => 'password'])->assertUnprocessable();
        $writer->memberships()->where('workspace_id', $this->other->id)->update(['is_active' => false]);
        Auth::forgetGuards();
        $this->deleteJson('/two-factor', ['password' => 'password'])->assertOk();
        $this->get('/bough/dashboard')->assertOk();
        $writer->memberships()->where('workspace_id', $this->other->id)->update(['is_active' => true]);
        Auth::forgetGuards();
        $this->get('/bough/dashboard')->assertRedirect('/two-factor');
    }

    public function test_recovery_codes_work_once_and_can_be_renewed(): void
    {
        $admin = $this->people['admin'];
        $old = $this->enrol($admin);
        $this->assertStringNotContainsString($old[0], json_encode($admin->refresh()->two_factor_recovery_codes));
        $try = function (string $code) use ($admin) {
            $this->signOut();
            $this->login($admin);

            return $this->post('/two-factor-challenge', ['code' => $code]);
        };
        $try($old[0])->assertRedirect('/bough/dashboard');
        $this->assertDatabaseHas('activity_log', ['action' => 'user.recovery_code_used', 'user_id' => $admin->id]);
        $try($old[0])->assertSessionHasErrors('code');
        $try($old[1])->assertRedirect('/bough/dashboard');
        $this->postJson('/two-factor/recovery-codes', ['password' => 'wrong'])->assertUnprocessable();
        $new = $this->postJson('/two-factor/recovery-codes', ['password' => 'password'])->assertOk()->json('data.recovery_codes');
        $this->assertCount(8, $new);
        $try($old[2])->assertSessionHasErrors('code');
        $try($new[0])->assertRedirect('/bough/dashboard');
    }

    public function test_guessing_is_limited_per_account_and_the_code_step_expires(): void
    {
        $admin = $this->people['admin'];
        $this->enrol($admin);
        $this->signOut();
        $this->login($admin);
        $this->travel(11)->minutes();
        $this->post('/two-factor-challenge', ['code' => $this->code($admin)])->assertRedirect('/login');
        $this->login($admin);
        foreach (range(1, 5) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.$attempt"])->post('/two-factor-challenge', ['code' => '000000']);
        }
        $this->post('/two-factor-challenge', ['code' => $this->code($admin)])->assertSessionHasErrors(['code' => 'Too many attempts. Wait a few minutes and try again.']);
        $this->assertGuest();
    }

    public function test_a_session_without_the_code_step_is_ended(): void
    {
        $admin = $this->people['admin'];
        $this->graceFrom('admin', now());
        // Another browser signed in before two-factor was set up.
        $this->login($admin);
        $before = session()->all();
        $this->enrol($admin);
        $this->signOut();
        $this->withSession($before)->get('/bough/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->signOut();
        $this->actingAs($admin->refresh())->getJson($this->url('clients'))->assertUnauthorized();
        $this->signOut();
        $this->withSession(['two_factor.passed' => 1, 'two_factor.pending' => ['user' => $admin->id, 'remember' => false, 'until' => 0]])->actingAs($admin)->get('/bough/dashboard')->assertRedirect('/login');
    }

    public function test_a_remember_me_cookie_from_before_does_not_skip_it(): void
    {
        $admin = $this->graceFrom('admin', now());
        $cookie = $this->login($admin, remember: true)->getCookie(Auth::guard('web')->getRecallerName())->getValue();
        $this->signOut();
        $this->withCookie(Auth::guard('web')->getRecallerName(), $cookie)->get('/bough/dashboard')->assertOk();
        $this->enrol($admin);
        $this->signOut();
        $this->withCookie(Auth::guard('web')->getRecallerName(), $cookie)->get('/bough/dashboard')->assertRedirect('/login');
        $this->signOut();
        $this->login($admin, remember: true);
        $fresh = $this->post('/two-factor-challenge', ['code' => $this->code($admin)])->getCookie(Auth::guard('web')->getRecallerName())->getValue();
        $this->signOut();
        $this->withCookie(Auth::guard('web')->getRecallerName(), $fresh)->get('/bough/dashboard')->assertOk();
    }

    public function test_google_sign_in_takes_the_same_steps(): void
    {
        config(['portal.google' => ['client_id' => 'id', 'client_secret' => 'secret', 'domain' => 'agency.example']]);
        $admin = $this->people['admin'];
        $google = function () use ($admin) {
            $this->signOut();
            parse_str((string) parse_url($this->get('/auth/google')->headers->get('Location'), PHP_URL_QUERY), $query);
            $claims = ['iss' => 'https://accounts.google.com', 'aud' => 'id', 'exp' => now()->addHour()->timestamp, 'nonce' => $query['nonce'], 'email_verified' => true, 'hd' => 'agency.example', 'sub' => '1', 'email' => $admin->email];
            Http::swap(new Factory);
            Http::fake(['oauth2.googleapis.com/*' => Http::response(['id_token' => 'x.'.rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=').'.y'])]);

            return $this->get('/auth/google/callback?'.http_build_query(['code' => 'c', 'state' => $query['state']]));
        };
        $google();
        $this->get('/bough/dashboard')->assertRedirect('/two-factor');
        // Nobody has to know a password they never chose.
        $this->postJson('/two-factor')->assertOk();
        $this->postJson('/two-factor/confirm', ['code' => $this->code($admin)])->assertOk();
        $google()->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => $this->code($admin)])->assertRedirect('/bough/dashboard');
    }

    public function test_only_another_super_admin_can_reset_it_with_their_own_password(): void
    {
        $admin = $this->people['admin'];
        $this->enrol($admin);
        $owner = $this->people['owner'];
        $this->enrol($owner);
        $path = "/admin/api/users/$admin->id/two-factor/reset";
        $this->postJson($path, ['password' => 'wrong'])->assertUnprocessable();
        $this->postJson("/admin/api/users/$owner->id/two-factor/reset", ['password' => 'password'])->assertForbidden();
        $this->postJson($path, ['password' => 'password'])->assertOk()->assertJsonPath('data.two_factor.enabled', false);
        $this->assertDatabaseHas('activity_log', ['action' => 'user.two_factor_reset', 'user_id' => $owner->id]);
        $this->signOut();
        $this->login($admin);
        $this->get('/bough/dashboard')->assertRedirect('/two-factor');
        $this->enrol($admin);
        $this->postJson("/admin/api/users/$owner->id/two-factor/reset", ['password' => 'password'])->assertForbidden();
        $this->assertNotNull($owner->refresh()->two_factor_confirmed_at);
    }

    public function test_the_console_can_reset_a_super_admin(): void
    {
        $owner = $this->people['owner'];
        $this->enrol($owner);
        $this->artisan('portal:two-factor-reset', ['email' => 'nobody@example.test', '--force' => true])->assertFailed();
        $this->artisan('portal:two-factor-reset', ['email' => $owner->email, '--force' => true])->assertSuccessful();
        $this->assertNull($owner->refresh()->two_factor_secret);
        $this->assertTrue(Hash::check('password', $owner->password));
    }

    public function test_it_stays_optional_for_everyone_else(): void
    {
        foreach (['sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
            $this->signOut();
            $this->login($this->people[$role]);
            $this->assertNull($this->reminder('/bough/dashboard'), $role);
        }
        $this->enrol($this->people['writer']);
        $this->deleteJson('/two-factor', ['password' => 'password'])->assertOk();
    }
}
