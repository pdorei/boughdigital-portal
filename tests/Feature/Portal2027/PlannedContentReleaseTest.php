<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Models\Article;
use App\Models\ClientRelease;
use App\Models\ContentCalendarEntry;
use App\Models\UserNotification;
use App\Services\Content\ContentCalendarService;
use App\Services\Portal\ClientPortalService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Planned content reaches the client only through their own Team Leader. */
class PlannedContentReleaseTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->travelTo('2027-03-11 02:00:00');
    }

    private function calendar(string $path = ''): string
    {
        return $this->url("clients/{$this->account->id}/content-calendar$path");
    }

    private function plan(string $role, string $title, array $more = []): int
    {
        return $this->as($role)->postJson($this->calendar(), ['title' => $title, 'content_type' => 'article', 'due_date' => '2027-03-20', ...$more])->assertCreated()->json('data.id');
    }

    /** @return list<string> what the client reads, the same on both of their pages */
    private function seen(): array
    {
        $plan = $this->as('client')->getJson($this->url('portal/plan'))->assertOk()->json('data.months.0.rows');
        $content = $this->getJson($this->url('portal/content'))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(array_column($plan, 'title'), array_column($content, 'title'));

        return array_column($plan, 'title');
    }

    private function waiting(string $role = 'team_leader'): array
    {
        return $this->as($role)->getJson($this->url('releases'))->assertOk()->json('data');
    }

    public function test_the_team_leader_releases_the_whole_plan_once(): void
    {
        $first = $this->plan('admin', 'Leases', ['target_keyword' => 'lease', 'notes' => 'INTERNAL']);
        $this->plan('admin', 'Wills', ['due_date' => '2027-03-18']);
        $this->assertSame([], $this->seen());
        $this->as('admin')->getJson($this->calendar())->assertJsonPath('data.0.awaits_release', true);

        $rows = $this->waiting();
        $this->assertCount(1, $rows);
        $this->assertSame([['Wills', null], ['Leases', 'lease']], array_map(fn ($entry) => [$entry['title'], $entry['keyword']], $rows[0]['entries']));
        $this->assertStringNotContainsString('INTERNAL', json_encode($rows));
        $this->assertSame(1, DatabaseContext::forWorkspace($this->space, fn () => UserNotification::query()->where('event', 'release.waiting')->count()), 'One notice for the plan, not one for each entry.');

        $url = $this->url("releases/{$rows[0]['id']}/decision");
        $this->as('admin')->postJson($url, ['approve' => true, 'content_hash' => $rows[0]['content_hash']])->assertForbidden();
        $this->as('team_leader')->postJson($url, ['approve' => true])->assertJsonValidationErrors('content_hash');
        $this->assertSame([], $this->seen());
        $this->as('team_leader')->postJson($url, ['approve' => true, 'content_hash' => $rows[0]['content_hash']])->assertOk()->assertJsonPath('data.status', 'released');
        $this->assertSame(['Wills', 'Leases'], $this->seen());
        $this->as('admin')->getJson($this->calendar("/$first"))->assertJsonPath('data.awaits_release', false);
    }

    public function test_what_changed_after_reading_is_not_released(): void
    {
        $entry = $this->plan('admin', 'Leases');
        $read = $this->waiting()[0];
        $this->as('admin')->patchJson($this->calendar("/$entry"), ['title' => 'Something else'])->assertOk();
        $this->as('team_leader')->postJson($this->url("releases/{$read['id']}/decision"), ['approve' => true, 'content_hash' => $read['content_hash']])->assertJsonValidationErrors('content_hash');
        $this->plan('admin', 'Added later');
        $this->as('team_leader')->postJson($this->url("releases/{$read['id']}/decision"), ['approve' => true, 'content_hash' => $read['content_hash']])->assertJsonValidationErrors('content_hash');
        $this->assertSame([], $this->seen());
    }

    public function test_the_team_leaders_own_entries_show_at_once_and_nothing_else_does(): void
    {
        $this->plan('admin', 'From the admin');
        $own = $this->plan('team_leader', 'From the leader');
        $this->assertSame(['From the leader'], $this->seen());
        $this->assertSame(['From the admin'], array_column($this->waiting()[0]['entries'], 'title'));

        // A date follows by itself; other words need the Team Leader again.
        $this->as('admin')->patchJson($this->calendar("/$own"), ['due_date' => '2027-03-22'])->assertOk()->assertJsonPath('data.awaits_release', false);
        $this->patchJson($this->calendar("/$own"), ['title' => 'Reworded'])->assertOk()->assertJsonPath('data.awaits_release', true);
        $this->assertSame([], $this->seen());
        $this->as('team_leader')->postJson($this->calendar("/$own/release"))->assertOk()->assertJsonPath('data.awaits_release', false);
        $this->patchJson($this->calendar("/$own"), ['title' => 'Better words'])->assertOk();
        $this->assertSame(['Better words'], $this->seen());
    }

    public function test_a_declined_plan_stays_hidden_until_somebody_asks_again(): void
    {
        $entry = $this->plan('admin', 'Leases');
        $this->as('team_leader')->postJson($this->url("releases/{$this->waiting()[0]['id']}/decision"), ['approve' => false, 'note' => 'Not yet'])->assertOk();
        $this->assertSame([[], []], [$this->waiting(), $this->seen()]);
        $this->as('admin')->postJson($this->calendar("/$entry/release"))->assertOk()->assertJsonPath('data.awaits_release', true);
        $this->assertCount(1, $this->waiting());
    }

    public function test_the_request_goes_when_nothing_is_left_to_show(): void
    {
        $deleted = $this->plan('admin', 'Deleted');
        $this->deleteJson($this->calendar("/$deleted"))->assertNoContent();
        $this->assertSame([], $this->waiting());
        $cancelled = $this->plan('admin', 'Cancelled');
        $this->patchJson($this->calendar("/$cancelled"), ['status' => 'cancelled'])->assertOk();
        $this->assertSame([], $this->waiting());
    }

    public function test_entries_from_a_connected_sheet_wait_too(): void
    {
        DatabaseContext::forWorkspace($this->space, fn () => app(ContentCalendarService::class)->create($this->account->refresh(), null, ['title' => 'From the sheet', 'due_date' => '2027-03-20'], 'google_sheet'));
        $this->assertSame([], $this->seen());
        $this->assertSame('Automatic', $this->waiting()[0]['requested_by']);
    }

    public function test_others_can_neither_show_nor_release(): void
    {
        $entry = $this->plan('admin', 'Leases');
        $read = $this->waiting()[0];
        $second = $this->member($this->space, UserRole::TeamLeader);
        $second->clientAccess()->syncWithoutDetaching([$this->account->id => ['workspace_id' => $this->space->id]]);
        $this->actingAs($second)->postJson($this->calendar("/$entry/release"))->assertOk()->assertJsonPath('data.awaits_release', true);
        $this->postJson($this->url("releases/{$read['id']}/decision"), ['approve' => true, 'content_hash' => $read['content_hash']])->assertForbidden();
        $this->as('client')->postJson($this->calendar("/$entry/release"))->assertNoAccess();
        $this->actingAs($this->member($this->other, UserRole::Admin))->postJson("/elsewhere/api/clients/{$this->account->id}/content-calendar/$entry/release")->assertNotFound();
        $this->assertSame([], $this->seen());

        $this->assertSame([false, 1], DatabaseContext::forWorkspace($this->space, fn () => [ContentCalendarEntry::query()->findOrFail($entry)->visible_to_client, ClientRelease::query()->where('status', 'waiting')->count()]));
    }

    private function begin(string $role, int $entry): int
    {
        return $this->as($role)->postJson($this->url("delivery/clients/{$this->account->id}/entries/$entry/start"))->assertSuccessful()->json('data.id');
    }

    /** Every address a client account can read, as one text. */
    private function everything(?int $piece = null): string
    {
        $this->as('client');
        $all = '';
        foreach (['portal/overview', 'portal/content', 'portal/plan', 'portal/requests', 'portal/ask', 'portal/reports', 'notifications'] as $path) {
            $all .= $this->getJson($this->url($path))->assertOk()->getContent();
        }
        $all .= $this->postJson($this->url('portal/ask'), ['question' => 'What are you working on?'])->assertSuccessful()->getContent();
        $all .= json_encode(DatabaseContext::forWorkspace($this->space, fn () => app(ClientPortalService::class)->records($this->account->refresh())));
        foreach (["clients/{$this->account->id}/content-calendar", "clients/{$this->account->id}/articles", 'delivery/plan', ...$piece ? ["portal/content/$piece", "clients/{$this->account->id}/articles/$piece"] : []] as $path) {
            $all .= $this->getJson($this->url($path))->getContent();
        }

        return $all.DatabaseContext::forWorkspace($this->space, fn () => UserNotification::query()->where('user_id', $this->people['client']->id)->pluck('text')->implode(' '));
    }

    public function test_a_started_piece_shows_no_title_until_the_team_leader_releases_it(): void
    {
        $entry = $this->plan('admin', 'SECRETTITLE', ['target_keyword' => 'secretkeyword']);
        $piece = $this->begin('admin', $entry);
        $this->assertStringNotContainsStringIgnoringCase('secret', $this->everything($piece));
        $this->as('client')->getJson($this->url("portal/content/$piece"))->assertNotFound();
        $this->postJson($this->url("portal/content/$piece/decision"), ['approve' => true])->assertNotFound();
        $this->as('admin')->getJson($this->calendar("/$entry"))->assertJsonPath('data.awaits_release', true);

        // Work goes on without showing it, and the request still waits.
        $this->as('admin')->patchJson($this->url("delivery/articles/$piece/brief"), ['brief' => ['summary' => 'About it'], 'due_date' => '2027-03-22'])->assertOk();
        $this->postJson($this->url("delivery/articles/$piece/actions/brief_ready"))->assertOk();
        $this->assertStringNotContainsStringIgnoringCase('secret', $this->everything($piece));

        $row = $this->waiting()[0];
        $this->assertSame(['SECRETTITLE'], array_column($row['entries'], 'title'));
        $this->as('team_leader')->postJson($this->url("releases/{$row['id']}/decision"), ['approve' => true, 'content_hash' => $row['content_hash']])->assertOk();
        $this->assertSame(['SECRETTITLE'], $this->seen());
        $this->as('client')->getJson($this->url("portal/content/$piece"))->assertOk()->assertJsonPath('data.title', 'SECRETTITLE');
        $this->assertSame([], $this->waiting());
    }

    public function test_deleting_the_calendar_entry_does_not_reveal_the_piece(): void
    {
        $entry = $this->plan('admin', 'SECRETTITLE');
        $piece = $this->begin('admin', $entry);
        $this->as('admin')->deleteJson($this->calendar("/$entry"))->assertNoContent();
        $this->assertStringNotContainsStringIgnoringCase('secret', $this->everything($piece));
        $this->assertSame([], $this->waiting());
    }

    public function test_a_piece_the_client_could_already_see_stays_visible_when_work_starts(): void
    {
        $entry = $this->plan('team_leader', 'Known to the client');
        $this->begin('admin', $entry);
        $this->assertSame(['Known to the client'], $this->seen());
        $this->assertSame([], $this->waiting());

        // Started by the Team Leader: that is their release.
        $second = $this->plan('admin', 'Started by the leader');
        $this->begin('team_leader', $second);
        $this->assertEqualsCanonicalizing(['Known to the client', 'Started by the leader'], $this->seen());
        $this->assertSame([], $this->waiting());
    }

    public function test_an_article_started_without_an_entry_waits_as_well(): void
    {
        $article = $this->as('admin')->postJson($this->url("clients/{$this->account->id}/articles"), ['title' => 'SECRETTITLE'])->assertCreated()->json('data.id');
        $this->postJson($this->url("delivery/articles/$article/start"), ['due_date' => '2027-03-20'])->assertSuccessful();
        $this->assertStringNotContainsStringIgnoringCase('secret', $this->everything($article));
        $this->assertSame(['SECRETTITLE'], array_column($this->waiting()[0]['entries'], 'title'));
    }

    public function test_sending_a_piece_to_the_client_is_a_release_too(): void
    {
        $piece = $this->begin('admin', $this->plan('admin', 'Leases'));
        DatabaseContext::forWorkspace($this->space, function () use ($piece): void {
            $article = Article::query()->findOrFail($piece);
            $article->fill(['stage' => 'tl_edit', 'content_body' => 'Some words'])->save();
            $article->scores()->create(['workspace_id' => $this->space->id, 'scored_by_user_id' => $this->people['team_leader']->id, 'score_type' => 'human', 'overall_score' => 90, 'tier' => 'A', 'article_revision' => $article->revision]);
        });
        $this->assertSame([], $this->seen());
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece/actions/send_to_client"))->assertOk();
        $this->assertSame(['Leases'], $this->seen());
        $this->assertSame([], $this->waiting());
    }
}
