<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\People\PullUpdates;
use App\Models\ActivityLog;
use App\Models\ArticleScore;
use App\Models\ArticleTransition;
use App\Models\NewsItem;
use App\Models\Policy;
use App\Models\TrainingModule;
use App\Models\TrainingResult;
use App\Models\UpdateSource;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WriterProfile;
use App\Services\Web\PublicPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Staff details, invitations, writer feedback, training, policies and updates. */
class PeopleCompletionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function mails(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($message) => $message->getOriginalMessage())->all();
    }

    public function test_a_new_staff_member_gets_a_link_that_works_once_and_no_password(): void
    {
        config(['portal.outbound_mail' => 'mail', 'mail.default' => 'array']);
        $new = ['name' => 'Robin', 'email' => 'robin@staff.example', 'role' => 'writer', 'phone' => '+61 400 000 111', 'location' => 'Perth', 'slack' => '@robin', 'hours_per_week' => 20, 'team_leader_id' => $this->people['team_leader']->id];
        $id = $this->as('admin')->postJson($this->url('users'), $new)->assertCreated()->assertJsonPath('invitation', 'sent')
            ->assertJsonPath('data.phone', '+61 400 000 111')->assertJsonPath('data.details.location', 'Perth')->assertJsonPath('data.details.team_leader', 'QA Team Leader')->json('data.id');
        [$mail] = $this->mails();
        $this->assertSame('robin@staff.example', $mail->getTo()[0]->getAddress());
        $this->assertStringNotContainsStringIgnoringCase('password:', $mail->getTextBody());
        $this->assertSame(1, preg_match('~http\S+/reset-password/(\w+)\?\S+~', $mail->getTextBody(), $link));
        $this->assertStringNotContainsString($link[1], DB::table('invitation_tokens')->sole()->token);
        $this->assertStringNotContainsString($link[1], ActivityLog::query()->get()->toJson());
        $this->postJson($this->url("users/$id/invite"))->assertUnprocessable();
        $this->as('writer')->postJson($this->url("users/$id/invite"))->assertNoAccess();
        auth()->logout();

        $this->get($link[0])->assertOk();
        $answer = ['token' => $link[1], 'email' => 'robin@staff.example', 'password' => 'A-long-password-1', 'password_confirmation' => 'A-long-password-1'];
        // The three-day link is not accepted as an ordinary reset link.
        $this->post('/reset-password', $answer)->assertSessionHasErrors('email');
        $this->travel(2)->days();
        $this->post('/reset-password', [...$answer, 'invited' => 1])->assertRedirect('/login');
        $this->post('/reset-password', [...$answer, 'invited' => 1])->assertSessionHasErrors('email');
        $this->assertTrue(password_verify('A-long-password-1', User::query()->find($id)->password));
    }

    public function test_an_invitation_expires_and_is_not_sent_where_it_should_not_be(): void
    {
        // Email is switched off: nothing is sent and nobody is told otherwise.
        $first = $this->as('admin')->postJson($this->url('users'), ['name' => 'Ash', 'email' => 'ash@staff.example', 'role' => 'va'])->assertCreated()->assertJsonPath('invitation', 'simulated')->json('data.id');
        $this->assertNull(User::query()->find($first)->invited_at);
        $this->assertSame(0, DB::table('invitation_tokens')->count());

        config(['portal.outbound_mail' => 'mail', 'mail.default' => 'array']);
        $this->postJson($this->url('users'), ['name' => 'Client', 'email' => 'c@client.example', 'role' => 'client'])->assertCreated()->assertJsonPath('invitation', 'client');
        $this->postJson($this->url('users'), ['email' => $this->foreignUser()->email, 'role' => 'va'])->assertSuccessful()->assertJsonPath('invitation', null);
        $this->assertSame([], $this->mails());
        $this->postJson($this->url("users/$first/invite"))->assertOk()->assertJsonPath('invitation', 'sent');
        $this->people['writer']->update(['last_login' => now()]);
        $this->postJson($this->url("users/{$this->people['writer']->id}/invite"))->assertUnprocessable();
        $this->as('owner')->postJson('/admin/api/users', ['name' => 'Pat', 'email' => 'pat@staff.example', 'password' => 'given-by-hand-1', 'memberships' => [['workspace_id' => $this->space->id, 'role' => 'va', 'is_active' => true]]])->assertCreated()->assertJsonPath('invitation', null);
        $this->as('admin')->postJson("/admin/api/users/$first/invite")->assertForbidden();

        preg_match('~/reset-password/(\w+)~', $this->mails()[0]->getTextBody(), $link);
        auth()->logout();
        $this->travel(73)->hours();
        $this->post('/reset-password', ['token' => $link[1], 'email' => 'ash@staff.example', 'invited' => 1, 'password' => 'A-long-password-1', 'password_confirmation' => 'A-long-password-1'])->assertSessionHasErrors('email');
    }

    private function foreignUser(): User
    {
        return User::query()->whereDoesntHave('memberships', fn ($q) => $q->where('workspace_id', $this->space->id))->where('role', '!=', 'super_admin')->first() ?? User::factory()->create(['role' => 'employee', 'workspace_id' => null]);
    }

    public function test_working_details_exist_for_every_staff_role_and_stay_in_their_workspace(): void
    {
        $leader = $this->people['team_leader'];
        foreach (['va', 'sales', 'team_leader'] as $role) {
            $this->as('admin')->patchJson($this->url("users/{$this->people[$role]->id}"), ['hours_per_week' => 30, 'slack' => "@$role"])->assertOk()->assertJsonPath('data.details.hours_per_week', 30);
        }
        $url = $this->url("users/{$this->people['va']->id}");
        $this->patchJson($url, ['team_leader_id' => $leader->id])->assertOk()->assertJsonPath('data.details.team_leader', $leader->name);
        $this->patchJson($url, ['team_leader_id' => $this->people['writer']->id])->assertUnprocessable()->assertJsonValidationErrors('team_leader_id');
        $this->patchJson($this->url("users/$leader->id"), ['team_leader_id' => $leader->id])->assertUnprocessable();
        $this->patchJson($url, ['hours_per_week' => 200])->assertUnprocessable();
        // The phone number belongs to the account, which other workspaces share.
        $this->patchJson($url, ['phone' => '1'])->assertUnprocessable();
        $this->as('owner')->patchJson("/admin/api/users/{$this->people['va']->id}", ['name' => 'QA VA', 'email' => $this->people['va']->email, 'phone' => '02 1234'])->assertOk()->assertJsonPath('data.phone', '02 1234');
        $list = collect($this->as('admin')->getJson($this->url('users'))->assertOk()->json('data'))->firstWhere('id', $this->people['va']->id);
        $this->assertSame(['02 1234', '@va', 30], [$list['phone'], $list['details']['slack'], $list['details']['hours_per_week']]);
        $this->patchJson($this->url("users/{$this->people['client']->id}"), ['slack' => '@client'])->assertOk();
        $this->assertFalse(WriterProfile::query()->where('user_id', $this->people['client']->id)->exists());
        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->as($role)->patchJson($url, ['slack' => 'x'])->assertNoAccess();
        }

        $va = $this->people['va'];
        $this->as('va')->post('/bough/profile', ['name' => $va->name, 'email' => $va->email, 'phone' => 'call me'])->assertSessionHasErrors('phone');
        $this->post('/bough/profile', ['name' => $va->name, 'email' => $va->email, 'phone' => '0400', 'location' => 'Hobart', 'slack' => '@me', 'hours_per_week' => 99])->assertSessionHasNoErrors();
        $profile = WriterProfile::query()->where('user_id', $va->id)->sole();
        $this->assertSame(['0400', 'Hobart', '@me', 30], [$va->refresh()->phone, $profile->location, $profile->slack, $profile->hours_per_week]);
        // Not a writer, so not in the list of writers.
        $this->assertSame([$this->people['writer']->id], array_column($this->as('admin')->getJson($this->url('people/writers'))->json('data'), 'id'));
    }

    public function test_the_writer_profile_shows_scores_reasons_and_suggested_training(): void
    {
        $this->travelTo('2027-03-10 02:00:00');
        $writer = $this->people['writer'];
        $writer->update(['phone' => '0400 1']);
        WriterProfile::query()->where('user_id', $writer->id)->update(['favourite_drink' => 'Tea']);
        $piece = $this->piece(['stage' => 'published', 'client_approved_at' => '2027-02-02', 'word_count' => 900, 'published_url' => 'https://acorn.example/a', 'published_at' => now()]);
        $score = fn ($type, $total, $eeat, $note = null) => ArticleScore::query()->create(['workspace_id' => $this->space->id, 'article_id' => $piece->id, 'score_type' => $type, 'overall_score' => $total, 'tier' => 'Tier 2', 'feedback' => $note, 'scored_by_user_id' => $type === 'human' ? $this->people['team_leader']->id : null,
            'category_scores' => ['structure' => 18, 'grammar' => 18, 'eeat' => $eeat, 'uniqueness' => 17, 'brief' => 18]]);
        $score('ai', 88, 17);
        $score('human', 83, 12, 'Cite the source.');
        ArticleTransition::query()->create(['workspace_id' => $this->space->id, 'article_id' => $piece->id, 'user_id' => $this->people['client']->id, 'from_stage' => 'client_review', 'to_stage' => 'revisions', 'note' => 'Shorter please']);
        $module = fn (string $title, array $more = []) => TrainingModule::query()->create(['workspace_id' => $this->space->id, 'title' => $title, 'format' => 'document', 'body' => 'x', 'is_published' => true, 'score_category' => 'eeat', ...$more]);
        $module('Research skills');
        $module('Draft only', ['is_published' => false]);
        $module('About grammar', ['score_category' => 'grammar']);
        TrainingResult::query()->create(['workspace_id' => $this->space->id, 'training_module_id' => $module('Finished')->id, 'user_id' => $writer->id, 'progress' => 100, 'completed_at' => now()]);

        $data = $this->as('team_leader')->getJson($this->url("people/writers/$writer->id"))->assertOk()->json('data');
        $this->assertSame(['0400 1', 'Tea', ['eeat'], ['Research skills']], [$data['phone'], $data['favourite_drink'], array_column($data['improve'], 'key'), array_column($data['suggested_training'], 'title')]);
        $this->assertSame([88, 83, -5], [$data['recent'][0]['ai'], $data['recent'][0]['team_leader'], $data['recent'][0]['difference']]);
        $this->assertSame(['2026-10', '2026-11', '2026-12', '2027-01', '2027-02', '2027-03'], array_column($data['months'], 'month'));
        $this->assertSame([[1, 900, null], [0, 0, 83]], array_map(fn ($month) => [$month['pieces'], $month['words'], $month['team_leader']], array_slice($data['months'], 4)));
        $this->assertEqualsCanonicalizing(['Cite the source.', 'Shorter please'], array_column($data['timeline'], 'text'));
        $this->assertStringNotContainsString($this->people['client']->name, json_encode($data['timeline']));
        $this->assertSame([$piece->title], array_column($data['performance'], 'title'));
        $this->assertNull($data['performance'][0]['clicks'], 'no figure is not a zero');
        DB::table('page_metrics')->insert(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'page' => '/a', 'date' => '2027-03-10', 'clicks' => 7, 'conversions' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $row = $this->getJson($this->url("people/writers/$writer->id"))->json('data.performance.0');
        $this->assertSame([7, 2, null], [$row['clicks'], $row['enquiries'], $row['best_position']]);

        // A Team Leader who may not open the client sees totals, but no titles or notes of it.
        DB::table('user_client_access')->where('user_id', $this->people['team_leader']->id)->delete();
        WriterProfile::query()->where('user_id', $writer->id)->update(['team_leader_id' => $this->people['team_leader']->id]);
        $data = $this->as('team_leader')->getJson($this->url("people/writers/$writer->id"))->assertOk()->json('data');
        $this->assertSame([[], [], []], [$data['recent'], $data['timeline'], $data['performance']]);
        $this->assertSame(1, $data['pieces']);
        $this->as('writer')->getJson($this->url('people/me'))->assertOk()->assertJsonPath('data.recent.0.difference', -5);
        $this->getJson($this->url("people/writers/$writer->id"))->assertNoAccess();
    }

    public function test_a_policy_of_an_admin_waits_for_a_super_admin(): void
    {
        $url = $this->url('people/policies');
        $data = ['title' => 'Leave', 'type' => 'document', 'audience' => ['writer'], 'body' => 'One'];
        $waiting = $this->as('admin')->postJson($url, $data)->assertOk()->assertJsonPath('data.0.published', false)->assertJsonPath('data.0.waiting.can_decide', false)->json('data.0');
        $id = $waiting['id'];
        $this->as('writer')->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("$url/$id/confirm", ['version' => 1])->assertNotFound();
        $decision = ['approve' => true, 'fingerprint' => $waiting['waiting']['fingerprint']];
        foreach (['admin', 'team_leader', 'writer', 'sales', 'va', 'client'] as $role) {
            $this->as($role)->postJson("$url/$id/decision", $decision)->assertForbidden();
        }
        $this->assertTrue(UserNotification::query()->where('user_id', $this->people['owner']->id)->where('event', 'policy.waiting')->where('path', '/bough/training?tab=policies')->exists());
        // Changed after it was read: the approval does not count for the new text.
        $this->as('admin')->putJson("$url/$id", [...$data, 'body' => 'Changed'])->assertOk();
        $this->as('owner')->postJson("$url/$id/decision", $decision)->assertUnprocessable()->assertJsonValidationErrors('fingerprint');
        $approve = fn () => $this->as('owner')->postJson("$url/$id/decision", ['approve' => true, 'fingerprint' => $this->getJson($url)->json('data.0.waiting.fingerprint')]);
        $approve()->assertOk()->assertJsonPath('data.0.version', 1)->assertJsonPath('data.0.waiting', null);
        $this->as('writer')->postJson("$url/$id/confirm", ['version' => 1])->assertOk()->assertJsonPath('data.0.read', true)->assertJsonPath('data.0.body', 'Changed')->assertJsonMissingPath('data.0.waiting');

        // The published text stays in force while a new one waits, and after it is declined.
        $this->as('admin')->putJson("$url/$id", [...$data, 'body' => 'Three'])->assertOk()->assertJsonPath('data.0.body', 'Changed')->assertJsonPath('data.0.waiting.body', 'Three');
        $this->as('owner')->postJson("$url/$id/decision", ['approve' => false, 'note' => 'Too strict', 'fingerprint' => $this->getJson($url)->json('data.0.waiting.fingerprint')])->assertOk();
        $this->as('admin')->getJson($url)->assertJsonPath('data.0.waiting.status', 'declined')->assertJsonPath('data.0.waiting.note', 'Too strict');
        $this->as('writer')->getJson($url)->assertJsonPath('data.0.version', 1)->assertJsonPath('data.0.read', true);

        // Another title alone asks nobody to confirm again.
        $this->as('admin')->putJson("$url/$id", [...$data, 'title' => 'Leave days', 'body' => 'Changed'])->assertOk();
        $approve()->assertOk()->assertJsonPath('data.0.title', 'Leave days')->assertJsonPath('data.0.version', 1)->assertJsonPath('data.0.read_count', 1);
        $this->assertSame(['published'], Policy::query()->sole()->versions()->pluck('status')->all());
        $this->people['owner']->refresh();
        $this->getJson('/elsewhere/api/people/policies')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/elsewhere/api/people/policies/$id/decision", $decision)->assertNotFound();
    }

    public function test_a_waiting_file_is_only_for_people_who_manage_policies(): void
    {
        $url = $this->url('people/policies');
        $data = ['title' => 'Leave', 'type' => 'policy', 'audience' => ['writer']];
        $upload = fn (string $name) => ['file' => UploadedFile::fake()->create($name, 5, 'application/pdf')];
        $this->as('admin')->post($url, [...$data, ...$upload('one.pdf')], ['Accept' => 'application/json'])->assertOk();
        $policy = Policy::query()->sole();
        $first = $policy->versions()->sole();
        $this->get("$url/$policy->id/file?waiting=1")->assertOk()->assertDownload('one.pdf');
        $this->getJson("$url/$policy->id/file")->assertNotFound();
        $this->as('writer')->getJson("$url/$policy->id/file?waiting=1")->assertNotFound();
        $this->as('admin')->post("$url/$policy->id", [...$data, '_method' => 'PUT', ...$upload('two.pdf')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.0.waiting.file.name', 'two.pdf');
        $this->as('owner')->postJson("$url/$policy->id/decision", ['approve' => true, 'fingerprint' => $this->getJson($url)->json('data.0.waiting.fingerprint')])->assertOk();
        $this->as('writer')->get("$url/$policy->id/file")->assertOk()->assertDownload('two.pdf');
        $this->assertNotSame($first->storage_path, $policy->refresh()->storage_path);
        Storage::disk($policy->storage_disk)->deleteDirectory("workspaces/{$this->space->id}/policies");
    }

    public function test_training_is_checked_before_it_is_published_and_progress_counts_the_slides(): void
    {
        $this->permit('team_leader', 'people.training.manage');
        $url = $this->url('people/training');
        $data = ['title' => 'Research', 'format' => 'slides', 'slides' => ['One', 'Two', 'Three'], 'narration' => ['Say one', '', 'Say three'], 'score_category' => 'eeat', 'quiz' => [['question' => 'A?', 'answers' => ['x', 'y'], 'correct' => 1]]];
        $this->as('team_leader')->postJson($url, [...$data, 'is_published' => true])->assertUnprocessable()->assertJsonValidationErrors('is_published');
        $id = $this->postJson($url, [...$data, 'is_published' => false])->assertOk()->assertJsonPath('data.verified', false)->json('data.id');
        $this->postJson("$url/$id/verify")->assertForbidden();
        $this->as('admin')->putJson("$url/$id", [...$data, 'is_published' => true])->assertOk()->assertJsonPath('data.verified', true);
        $this->as('team_leader')->putJson("$url/$id", [...$data, 'title' => 'Research skills', 'is_published' => true])->assertOk()->assertJsonPath('data.verified', true);
        $this->putJson("$url/$id", [...$data, 'slides' => ['Other'], 'is_published' => true])->assertUnprocessable();
        $this->postJson($url, [...$data, 'score_category' => 'nonsense'])->assertUnprocessable();

        $track = fn (int $slides) => $this->postJson("$url/$id/progress", ['slides' => $slides]);
        $this->as('writer');
        $track(1)->assertOk()->assertJsonPath('data.progress', 25);
        $track(3)->assertJsonPath('data.progress', 75);
        $track(1)->assertJsonPath('data.progress', 75);
        $track(99)->assertJsonPath('data.progress', 75);
        $this->postJson("$url/$id/submit", ['answers' => [0]])->assertOk();
        $this->assertSame(75, TrainingResult::query()->sole()->progress);
        $this->postJson("$url/$id/submit", ['answers' => [1]])->assertOk();
        $this->assertSame(100, TrainingResult::query()->sole()->progress);
        $this->as('client')->postJson("$url/$id/progress", ['slides' => 1])->assertNoAccess();
    }

    public function test_claude_writes_the_chosen_format(): void
    {
        $this->connectClaude();
        $answer = ['title' => 'Research', 'body' => 'Intro.', 'slides' => ['One', ' ', 'Two'], 'narration' => ['Say one', 'Say two', 'Too many'], 'quiz' => []];
        $this->fakeClaude(json_encode($answer), json_encode($answer));
        $url = $this->url('people/training-draft');
        $this->as('admin')->postJson($url, ['topic' => 'Research', 'format' => 'video'])->assertOk()->assertJsonPath('data.format', 'video')->assertJsonPath('data.slides', ['One', 'Two'])->assertJsonPath('data.narration', ['Say one', 'Say two'])->assertJsonPath('data.is_published', false)->assertJsonPath('data.verified', false);
        $this->postJson($url, ['topic' => 'Research'])->assertOk()->assertJsonPath('data.slides', []);
        $this->postJson($url, ['topic' => 'Research', 'format' => 'film'])->assertUnprocessable();
    }

    public function test_a_source_can_go_while_its_updates_stay_and_an_update_does_not_come_back(): void
    {
        $this->app->instance(PublicPage::class, new PublicPage(fn (string $host): array => str_ends_with($host, '.example') ? ['93.184.216.34'] : []));
        Http::preventStrayRequests();
        $page = fn (string ...$titles) => '<html><body><nav><a href="/x">Contact</a></nav><main>'.implode('', array_map(fn ($title, $i) => "<h2><a href=\"/p/$title\">All about topic $title</a></h2>", $titles, array_keys($titles))).'</main></body></html>';
        $home = $page('a', 'b', 'c', 'd', 'e');
        Http::fake(function ($request) use (&$home) {
            return $request->url() === 'https://blog.example' ? Http::response($home) : Http::response('', 404);
        });
        $source = $this->as('admin')->postJson($this->url('people/sources'), ['url' => 'https://blog.example'])->assertCreated()->json('data.id');
        PullUpdates::dispatchSync($this->space->id);
        // No feed and no dates: only the top headlines at first, later only what is new.
        $this->assertSame(['a', 'b', 'c'], NewsItem::query()->orderBy('url')->pluck('url')->map(fn ($url) => basename($url))->all());
        $home = $page('z', 'a', 'b', 'c', 'd', 'e');
        PullUpdates::dispatchSync($this->space->id);
        $this->assertSame(['a', 'b', 'c', 'z'], NewsItem::query()->orderBy('url')->pluck('url')->map(fn ($url) => basename($url))->all());

        $item = NewsItem::query()->where('url', 'like', '%/z')->sole();
        $this->as('writer')->deleteJson($this->url("people/news/$item->id"))->assertForbidden();
        $this->as('admin')->deleteJson($this->url("people/news/$item->id"))->assertOk();
        PullUpdates::dispatchSync($this->space->id);
        $this->getJson($this->url('people/news'))->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame(4, NewsItem::query()->count());

        $this->as('writer')->deleteJson($this->url("people/sources/$source"))->assertForbidden();
        $this->as('admin')->deleteJson($this->url("people/sources/$source"))->assertOk();
        $this->getJson($this->url('people/news'))->assertJsonCount(3, 'data')->assertJsonCount(0, 'sources');
        $this->postJson($this->url('people/news'), ['title' => 'x', 'url' => 'https://blog.example/new'])->assertUnprocessable();
        $checked = UpdateSource::query()->sole()->checked_at;
        $this->travel(1)->days();
        PullUpdates::dispatchSync($this->space->id);
        $this->assertEquals($checked, UpdateSource::query()->sole()->checked_at);
        $this->postJson($this->url('people/sources'), ['url' => 'https://blog.example/'])->assertCreated()->assertJsonPath('data.id', $source);
        $this->getJson($this->url('people/news'))->assertJsonCount(1, 'sources');
    }

    public function test_a_linkedin_post_is_pasted_and_topics_can_be_chosen(): void
    {
        $this->as('admin')->postJson($this->url('people/sources'), ['url' => 'https://www.linkedin.com/in/someone'])->assertCreated()->assertJsonPath('data.type', 'linkedin');
        $post = ['title' => 'On search', 'url' => 'https://www.linkedin.com/posts/one', 'text' => 'A long post about search.'];
        $this->postJson($this->url('people/news'), $post)->assertCreated();
        $this->assertSame(['A long post about search.', null], [NewsItem::query()->sole()->summary, NewsItem::query()->sole()->summary_by]);
        $this->postJson($this->url('people/news'), $post)->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->connectClaude();
        $this->fakeClaude(json_encode(['items' => [['item' => 0, 'summary' => 'Search moved.', 'tags' => ['SEO']]]]));
        $this->postJson($this->url('people/news'), [...$post, 'url' => 'https://www.linkedin.com/posts/two'])->assertCreated();
        $list = $this->getJson($this->url('people/news?tag=seo'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.summary_by', 'claude')->assertJsonPath('data.0.site', 'linkedin.com')->assertJsonPath('topics', ['seo']);
        $this->assertNotNull($list->json('sources.0.last_item_at'));

        // Topics of another client are not listed to someone without that client.
        $other = $this->client($this->space, 'hidden-client');
        NewsItem::query()->create(['workspace_id' => $this->space->id, 'update_source_id' => UpdateSource::query()->sole()->id, 'client_id' => $other->id, 'title' => 'x', 'url' => 'https://www.linkedin.com/posts/3', 'tags' => ['secret topic'], 'published_at' => now()]);
        $this->as('writer')->getJson($this->url('people/news'))->assertJsonPath('topics', ['seo']);
    }
}
