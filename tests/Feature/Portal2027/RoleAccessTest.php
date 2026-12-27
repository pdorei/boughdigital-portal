<?php

namespace Tests\Feature\Portal2027;

use App\Models\Policy;
use App\Models\UserNotification;
use App\Support\Routing\WorkspaceFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    /** Which pages each role opens with the default grants. */
    public function test_pages_open_only_for_the_right_roles(): void
    {
        $pages = [
            'admin' => ['links', 'sales', 'inbox', 'action-plans', 'calendar', 'pieces', 'content-types', 'uploads', 'performance', 'reviews', 'writers', 'training', 'updates', 'accounting'],
            'sales' => ['sales', 'inbox', 'training', 'updates'],
            'team_leader' => ['links', 'inbox', 'action-plans', 'calendar', 'pieces', 'content-types', 'uploads', 'performance', 'reviews', 'writers', 'training', 'updates'],
            'writer' => ['links', 'pieces', 'my-work', 'training', 'updates', 'my-pay'],
            'va' => ['links', 'pieces', 'uploads', 'training', 'updates'],
            'client' => array_keys(WorkspaceFeatures::CLIENT),
        ];
        foreach ($pages as $role => $allowed) {
            $this->as($role);
            foreach (array_keys([...WorkspaceFeatures::STAFF, ...WorkspaceFeatures::CLIENT]) as $page) {
                $this->assertSame(in_array($page, $allowed, true) ? 200 : 403, $this->get("/bough/$page")->status(), "$role $page");
                $this->assertContains($this->get("/elsewhere/$page")->status(), [403, 404]);
            }
        }
    }

    public function test_prices_and_margin_stay_with_admins_while_team_leaders_see_the_offer(): void
    {
        $url = $this->url("clients/{$this->account->id}/profile");
        $this->as('admin')->putJson("$url/terms", ['billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 1000])->assertOk()->assertJsonPath('data.commercial.margin_percent', '35.00')->assertJsonPath('data.offer.per_word', 0.13);
        $body = $this->as('team_leader')->getJson($url)->assertOk()->assertJsonPath('data.commercial', null)->assertJsonPath('data.offer.per_word', 0.13)->getContent();
        $this->assertStringNotContainsString('1000', $body);
        $this->assertStringNotContainsString('35.00', $body);
        $this->putJson("$url/terms", ['billing_model' => 'retainer', 'currency' => 'AUD'])->assertForbidden();
        $this->as('writer')->getJson($url)->assertOk()->assertJsonPath('data.offer', null)->assertJsonPath('data.access', null);
        $this->assertStringNotContainsString('1000', DB::table('activity_log')->pluck('details')->implode(' '));
        $this->as('writer')->patchJson($this->url("clients/{$this->account->id}"), ['team_leader_id' => null])->assertForbidden();
    }

    public function test_writers_do_not_see_client_contacts(): void
    {
        foreach (['writer', 'va'] as $role) {
            $this->as($role)->getJson($this->url("clients/{$this->account->id}/profile"))->assertOk()->assertJsonPath('data.contacts', null);
        }
    }

    public function test_client_logins_are_encrypted_and_revealing_one_is_logged(): void
    {
        $url = $this->url("clients/{$this->account->id}/profile/access");
        $id = $this->as('admin')->postJson($url, ['service' => 'WordPress', 'status' => 'granted', 'login' => 'acorn-admin', 'secret' => 'hunter2'])->assertOk()->assertDontSee('hunter2')->json('data.access.0.id');
        $this->assertStringNotContainsString('hunter2', json_encode(DB::table('client_access_details')->first()));
        $this->as('team_leader')->getJson($this->url("clients/{$this->account->id}/profile"))->assertJsonPath('data.access.0.has_login', true)->assertDontSee('acorn-admin');
        $this->postJson("$url/$id/reveal")->assertForbidden();
        $this->as('admin')->postJson("$url/$id/reveal")->assertOk()->assertJsonPath('data.secret', 'hunter2');
        $this->assertDatabaseHas('activity_log', ['action' => 'client.access_revealed']);
    }

    public function test_a_team_leader_reaches_only_granted_clients(): void
    {
        $sibling = $this->client($this->space, 'birch-dental');
        $piece = $this->piece(['client_id' => $sibling->id, 'due_date' => now()->toDateString(), 'title' => 'SIBLING']);
        $this->as('team_leader')->getJson($this->url("delivery/articles/$piece->id"))->assertNotFound();
        $this->getJson($this->url("reporting/clients/$sibling->id/performance"))->assertNoAccess();
        foreach (['delivery/plan?tab=all', 'delivery/uploads', 'reporting/surveys', 'reporting/clients'] as $path) {
            $content = $this->getJson($this->url($path))->assertOk()->getContent();
            $this->assertStringNotContainsString('SIBLING', $content);
            $this->assertStringNotContainsString('Birch', $content);
        }
        $this->as('admin')->getJson($this->url("delivery/articles/$piece->id"))->assertOk();
    }

    public function test_removing_a_permission_takes_effect_at_once(): void
    {
        $this->as('admin')->getJson($this->url('money/invoices'))->assertOk();
        DB::table('role_permissions')->where('role', 'admin')->where('permission', 'like', 'money.%')->delete();
        $this->as('admin')->getJson($this->url('money/invoices'))->assertForbidden();
        $this->get('/bough/accounting')->assertForbidden();
        $this->getJson($this->url('reporting/agency'))->assertOk()->assertJsonPath('data.finance', null);
    }

    public function test_notifications_belong_to_one_person_in_one_workspace(): void
    {
        foreach ([[$this->people['writer']->id, $this->space->id, 'mine'], [$this->people['admin']->id, $this->space->id, 'other person']] as [$user, $space, $text]) {
            UserNotification::query()->create(['workspace_id' => $space, 'user_id' => $user, 'event' => 'x', 'text' => $text, 'dedupe_key' => $text]);
        }
        $this->as('writer')->getJson($this->url('notifications'))->assertOk()->assertJsonPath('unread', 1)->assertJsonPath('data.0.text', 'mine')->assertJsonCount(1, 'data');
        $this->postJson($this->url('notifications/read'))->assertJsonPath('unread', 0);
        $this->assertSame(1, UserNotification::query()->whereNull('read_at')->count());
        foreach (['sales', 'client'] as $role) {
            $this->as($role)->getJson($this->url('notifications'))->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_quiz_answers_stay_on_the_server_and_policies_need_a_new_confirmation_per_version(): void
    {
        $module = $this->as('admin')->postJson($this->url('people/training'), ['title' => 'Style', 'format' => 'document', 'body' => 'Read', 'is_published' => true, 'quiz' => [['question' => 'A?', 'answers' => ['x', 'y'], 'correct' => 1]]])->assertOk()->json('data.id');
        $this->as('writer')->getJson($this->url("people/training/$module"))->assertOk()->assertJsonMissingPath('data.quiz.0.correct');
        $this->postJson($this->url("people/training/$module/submit"), ['answers' => [0]])->assertOk()->assertJsonPath('data.passed', false);
        $this->postJson($this->url("people/training/$module/submit"), ['answers' => [1]])->assertOk()->assertJsonPath('data.passed', true);
        $this->postJson($this->url('people/training'), ['title' => 'x', 'format' => 'document'])->assertForbidden();

        $policy = ['title' => 'AI policy', 'type' => 'policy', 'audience' => ['writer'], 'body' => 'One'];
        $this->as('owner')->postJson($this->url('people/policies'), $policy)->assertOk();
        $id = Policy::query()->sole()->id;
        $this->as('writer')->postJson($this->url("people/policies/$id/confirm"), ['version' => 1])->assertOk()->assertJsonPath('data.0.read', true);
        $this->as('va')->getJson($this->url('people/policies'))->assertJsonCount(0, 'data');
        $this->as('owner')->putJson($this->url("people/policies/$id"), [...$policy, 'body' => 'Two'])->assertOk();
        $this->as('writer')->postJson($this->url("people/policies/$id/confirm"), ['version' => 1])->assertUnprocessable();
        $this->getJson($this->url('people/policies'))->assertJsonPath('data.0.read', false);
    }

    public function test_a_workspace_without_an_admin_still_works(): void
    {
        $this->people['admin']->membershipFor($this->space)->delete();
        $this->as('team_leader')->getJson($this->url('delivery/plan'))->assertOk();
        $this->as('owner')->getJson($this->url('reporting/agency'))->assertOk();
        $this->account->update(['team_leader_id' => null]);
        $this->as('client')->postJson($this->url('portal/requests'), ['body' => 'Hello'])->assertCreated();
        $this->assertTrue(UserNotification::query()->where('user_id', $this->people['owner']->id)->exists(), 'a Super Admin hears about it');
    }

    public function test_upwork_stays_with_super_admins_and_its_badge_counts_load(): void
    {
        $this->as('owner')->getJson('/admin/api/nav-badges')->assertOk()->assertJsonPath('data.upwork-review', 0);
        foreach (['admin', 'sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->getJson('/admin/api/nav-badges')->assertForbidden();
            $this->getJson('/admin/api/operations/prompts')->assertForbidden();
        }
    }
}
