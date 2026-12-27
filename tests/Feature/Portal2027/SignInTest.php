<?php

namespace Tests\Feature\Portal2027;

use App\Models\MagicLink;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class SignInTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function login(User $user)
    {
        return $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    }

    private function code(User $user, int $offset = 0): string
    {
        return TwoFactorService::codeFor($user->refresh()->two_factor_secret, intdiv(now()->timestamp, 30) + $offset);
    }

    public function test_one_time_codes_match_the_published_test_vectors(): void
    {
        // RFC 6238 appendix B, SHA-1, last six digits.
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 20000000000 => '353130'] as $time => $expected) {
            $this->assertSame($expected, TwoFactorService::codeFor('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv($time, 30)));
        }
    }

    public function test_two_factor_is_asked_for_before_anyone_is_signed_in(): void
    {
        $user = $this->people['admin'];
        $this->actingAs($user)->postJson('/two-factor', ['password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/two-factor', ['password' => 'password'])->assertOk()->assertHeader('Cache-Control');
        $this->postJson('/two-factor/confirm', ['code' => '000000'])->assertUnprocessable();
        $codes = $this->postJson('/two-factor/confirm', ['code' => $this->code($user)])->assertOk()->json('data.recovery_codes');
        $this->assertStringNotContainsString($user->refresh()->two_factor_secret, json_encode(\DB::table('users')->find($user->id)));
        $this->assertArrayNotHasKey('two_factor_secret', $user->toArray());
        Auth::logout();
        $this->flushSession();

        $this->login($user)->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->get('/bough/dashboard')->assertRedirect('/login');
        $this->post('/two-factor-challenge', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->travel(1)->minutes();
        $code = $this->code($user);
        $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/bough/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->post('/logout');
        $this->login($user);
        $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
        $this->post('/two-factor-challenge', ['code' => strtoupper($codes[0])])->assertRedirect('/bough/dashboard');
        $this->post('/logout');
        $this->login($user);
        $this->post('/two-factor-challenge', ['code' => $codes[0]])->assertSessionHasErrors('code');
        foreach (range(1, 6) as $ignored) {
            $last = $this->post('/two-factor-challenge', ['code' => '111111']);
        }
        $last->assertSessionHasErrors(['code' => 'Too many attempts. Wait a few minutes and try again.']);
    }

    public function test_required_two_factor_blocks_admins_until_it_is_set_up(): void
    {
        config(['portal.require_two_factor' => true]);
        foreach (['admin' => '/bough/dashboard', 'owner' => '/admin/dashboard'] as $role => $path) {
            $this->as($role)->get($path)->assertRedirect('/two-factor');
            $this->get('/two-factor')->assertOk();
        }
        $this->as('admin')->getJson($this->url('clients'))->assertForbidden();
        $this->as('writer')->get('/bough/dashboard')->assertOk();
        $this->as('client')->get('/bough/dashboard')->assertOk();
    }

    public function test_magic_links_are_for_client_accounts_work_once_and_reveal_nothing(): void
    {
        $sent = [];
        Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$sent) {
            $sent[] = $text;
        });
        $both = $this->people['client'];
        $answers = [];
        foreach ([$both->email, $this->people['admin']->email, $this->people['owner']->email, 'nobody@example.test'] as $email) {
            $response = $this->post('/client-login', ['email' => $email])->assertSessionHasNoErrors();
            $answers[] = [$response->status(), session('status')];
        }
        $this->assertCount(1, array_unique($answers, SORT_REGULAR));
        // The test application repeats after-response work on every request, so only distinct emails count.
        $this->assertCount(1, array_unique($sent));
        preg_match('~/client-login/(\w+)~', $sent[0], $match);
        $this->assertNotSame($match[1], MagicLink::query()->sole()->token_hash);
        $this->get("/client-login/$match[1]")->assertOk();
        $this->assertGuest();
        $this->post('/client-login/confirm', ['token' => $match[1]])->assertRedirect('/bough/dashboard');
        $this->assertAuthenticatedAs($both);
        $this->post('/logout');
        $this->post('/client-login/confirm', ['token' => $match[1]])->assertRedirect('/client-login');
        $this->assertGuest();
    }

    public function test_magic_links_expire_and_stop_when_the_account_gains_a_staff_role(): void
    {
        $user = $this->people['client'];
        $make = fn (string $token) => MagicLink::query()->create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(15)]);
        $make('first');
        $this->travel(16)->minutes();
        $this->post('/client-login/confirm', ['token' => 'first'])->assertRedirect('/client-login');
        $make('second');
        $user->workspaces()->attach($this->other, ['role' => 'admin']);
        $this->post('/client-login/confirm', ['token' => 'second'])->assertRedirect('/client-login');
        $this->assertGuest();
    }

    public function test_google_sign_in_accepts_only_known_staff_of_the_configured_domain(): void
    {
        $this->get('/auth/google')->assertNotFound();
        config(['portal.google' => ['client_id' => 'id', 'client_secret' => 'secret', 'domain' => 'agency.example']]);
        $attempt = function (array $claims, ?string $state = null) {
            parse_str((string) parse_url($this->get('/auth/google')->headers->get('Location'), PHP_URL_QUERY), $query);
            $token = 'x.'.rtrim(strtr(base64_encode(json_encode(['iss' => 'https://accounts.google.com', 'aud' => 'id', 'exp' => now()->addHour()->timestamp, 'nonce' => $query['nonce'], 'email_verified' => true, 'hd' => 'agency.example', 'sub' => '1', ...$claims])), '+/', '-_'), '=').'.y';
            Http::swap(new Factory);
            Http::fake(['oauth2.googleapis.com/*' => Http::response(['id_token' => $token])]);

            return $this->get('/auth/google/callback?'.http_build_query(['code' => 'c', 'state' => $state ?? $query['state']]));
        };
        $staff = $this->people['team_leader'];
        foreach ([['email' => 'stranger@agency.example'], ['email' => $staff->email, 'hd' => 'other.example'], ['email' => $staff->email, 'nonce' => 'x'], ['email' => $staff->email, 'aud' => 'x'], ['email' => $staff->email, 'email_verified' => false], ['email' => $this->people['client']->email]] as $claims) {
            $attempt($claims)->assertRedirect('/login');
            $this->assertGuest();
        }
        $attempt(['email' => $staff->email], 'forged')->assertRedirect('/login');
        $attempt(['email' => $staff->email])->assertRedirect('/bough/dashboard');
        $this->assertAuthenticatedAs($staff);
        $this->assertSame('1', $staff->refresh()->google_id);
    }
}
