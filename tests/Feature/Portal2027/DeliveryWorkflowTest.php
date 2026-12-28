<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Models\Article;
use App\Models\OutboxMessage;
use App\Models\UserNotification;
use App\Services\Delivery\DeliveryWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class DeliveryWorkflowTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private const SCORE = ['categories' => ['structure' => 18, 'grammar' => 18, 'eeat' => 17, 'uniqueness' => 18, 'brief' => 19], 'notes' => 'Good'];

    private function act(string $role, Article $piece, string $action, array $data = [])
    {
        return $this->as($role)->postJson($this->url("delivery/articles/$piece->id/actions/$action"), $data);
    }

    public function test_what_the_team_leader_wants_changed_is_with_the_comments_for_the_writer(): void
    {
        $piece = $this->piece(['stage' => 'tl_edit']);
        $this->act('team_leader', $piece, 'request_revisions')->assertUnprocessable();
        $this->act('team_leader', $piece, 'request_revisions', ['note' => 'Add an example.'])->assertOk()->assertJsonPath('data.stage', 'revisions');
        $comment = $piece->comments()->sole();
        $this->assertSame(['Add an example.', $this->people['team_leader']->id, false], [$comment->body, $comment->user_id, $comment->from_client]);
        $this->assertStringContainsString('Add an example.', $this->as('writer')->getJson($this->url("delivery/articles/$piece->id"))->assertOk()->getContent());
    }

    public function test_what_was_planned_in_the_calendar_comes_along_to_the_piece(): void
    {
        $planned = ['word_target' => 1400, 'meta_title' => 'Wills in plain words', 'meta_description' => 'What a will is for.'];
        $entry = $this->account->calendarEntries()->create(['workspace_id' => $this->space->id, 'title' => 'Wills explained', 'content_type' => 'article', 'status' => 'planned', 'due_date' => now()->addWeek()->toDateString(), 'search_volume' => 320, ...$planned]);
        $this->as('team_leader')->postJson($this->url("delivery/clients/{$this->account->id}/entries/$entry->id/start"))->assertSuccessful();
        $piece = $entry->refresh()->article;
        $this->assertSame([...$planned, 'expected_volume' => 320], $piece->only([...array_keys($planned), 'expected_volume']));
    }

    public function test_a_piece_goes_from_the_calendar_to_published(): void
    {
        $entry = $this->account->calendarEntries()->create(['workspace_id' => $this->space->id, 'title' => 'Wills explained', 'content_type' => 'article', 'status' => 'planned', 'due_date' => now()->addWeek()->toDateString(), 'target_keyword' => 'wills']);
        $id = $this->as('team_leader')->postJson($this->url("delivery/clients/{$this->account->id}/entries/$entry->id/start"), ['word_target' => 10])->assertCreated()->json('data.id');
        $piece = Article::query()->findOrFail($id);
        $this->postJson($this->url("delivery/clients/{$this->account->id}/entries/$entry->id/start"))->assertUnprocessable();
        $this->act('team_leader', $piece, 'brief_ready')->assertUnprocessable();
        $this->patchJson($this->url("delivery/articles/$id/brief"), ['brief' => ['summary' => 'Explain wills']])->assertOk();
        $this->act('team_leader', $piece, 'brief_ready')->assertOk()->assertJsonPath('data.stage', 'brief_ready');
        $this->act('team_leader', $piece, 'start_writing')->assertUnprocessable();
        $this->postJson($this->url("delivery/articles/$id/assign"), ['writer_id' => $this->people['writer']->id])->assertOk();
        $this->assertSame('0.1000', (string) $piece->refresh()->writer_rate);

        $this->as('writer')->putJson($this->url("delivery/articles/$id"), ['title' => 'Wills explained', 'body' => '<p>A will says who gets what.</p>', 'revision' => $piece->revision])->assertOk()->assertJsonPath('data.stage', 'writing');
        $this->act('writer', $piece, 'submit')->assertOk()->assertJsonPath('data.stage', 'tl_edit');
        $this->act('writer', $piece, 'send_to_client')->assertForbidden();
        $this->act('team_leader', $piece, 'send_to_client')->assertUnprocessable();
        $this->postJson($this->url("delivery/articles/$id/score"), self::SCORE)->assertOk()->assertJsonPath('data.scores.0.total', 90)->assertJsonPath('data.scores.0.type', 'human');
        $this->act('team_leader', $piece, 'send_to_client')->assertOk()->assertJsonPath('data.stage', 'client_review');
        $this->assertSame('waiting', OutboxMessage::query()->sole()->status->value, 'the email about it still needs approval');

        $this->act('va', $piece, 'publish', ['published_url' => 'https://acorn.example/wills'])->assertUnprocessable();
        $this->as('client')->postJson($this->url("portal/content/$id/decision"), ['approve' => true])->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->act('va', $piece, 'publish')->assertUnprocessable();
        $this->act('va', $piece, 'publish', ['published_url' => 'https://acorn.example/wills'])->assertOk()->assertJsonPath('data.stage', 'published');
        $this->assertSame('published', $piece->refresh()->status->value);
        $this->assertNotNull($piece->client_approved_at);
        $this->assertSame(['not_started', 'brief_ready', 'writing', 'submitted', 'ai_check', 'tl_edit', 'client_review', 'approved', 'published'], $piece->transitions()->oldest('id')->get()->map(fn ($row) => $row->to_stage->value ?? $row->to_stage)->all());
        $this->assertTrue(UserNotification::query()->where('event', 'piece.client_approved')->where('user_id', $this->people['va']->id)->exists());
    }

    public function test_the_old_article_screens_cannot_skip_steps(): void
    {
        $piece = $this->piece(['stage' => 'tl_edit', 'status' => 'review']);
        $url = $this->url("clients/{$this->account->id}/articles/$piece->id");
        foreach (['admin', 'owner', 'team_leader'] as $role) {
            $this->as($role)->patchJson($url, ['status' => 'approved'])->assertForbidden();
            $this->patchJson($url, ['status' => 'published', 'published_url' => 'https://x.example'])->assertForbidden();
            $this->patchJson($url, ['published_at' => now()->toISOString()])->assertForbidden();
            $this->patchJson($url, ['assigned_writer_id' => null])->assertForbidden();
        }
        $this->as('admin')->patchJson($url, ['stage' => 'published', 'meta_title' => 'Title'])->assertOk();
        $this->assertSame('tl_edit', $piece->refresh()->stage->value);
        $this->act('team_leader', $piece, 'publish', ['published_url' => 'https://x.example'])->assertUnprocessable();
        $this->act('team_leader', $piece, 'nonsense')->assertNotFound();
        $this->as('admin')->deleteJson($url)->assertUnprocessable();
    }

    public function test_text_is_locked_while_checked_reviewed_and_approved(): void
    {
        foreach (['ai_check', 'client_review', 'approved', 'delivered', 'published'] as $stage) {
            $piece = $this->piece(['stage' => $stage, 'title' => $stage]);
            foreach (['writer', 'team_leader', 'admin', 'owner'] as $role) {
                $this->as($role)->putJson($this->url("delivery/articles/$piece->id"), ['title' => 'x', 'body' => 'changed', 'revision' => $piece->revision])->assertForbidden();
                $this->patchJson($this->url("clients/{$this->account->id}/articles/$piece->id"), ['content_body' => 'changed'])->assertForbidden();
            }
        }
        $piece = $this->piece(['stage' => 'tl_edit']);
        $this->as('writer')->putJson($this->url("delivery/articles/$piece->id"), ['title' => 'x', 'body' => 'changed', 'revision' => $piece->revision])->assertForbidden();
        $this->as('team_leader')->putJson($this->url("delivery/articles/$piece->id"), ['title' => 'x', 'body' => 'changed', 'revision' => $piece->revision])->assertOk();
    }

    public function test_an_edit_after_scoring_needs_a_new_score(): void
    {
        $piece = $this->piece(['stage' => 'tl_edit']);
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/score"), self::SCORE)->assertOk();
        $this->putJson($this->url("delivery/articles/$piece->id"), ['title' => 'x', 'body' => 'changed', 'revision' => $piece->refresh()->revision])->assertOk();
        $this->act('team_leader', $piece, 'send_to_client')->assertUnprocessable()->assertJsonValidationErrors('score');
    }

    public function test_a_stale_save_overwrites_nothing(): void
    {
        $piece = $this->piece();
        $first = $piece->revision;
        $this->as('writer')->putJson($this->url("delivery/articles/$piece->id"), ['title' => 'A', 'body' => 'from the writer', 'revision' => $first])->assertOk();
        $this->as('team_leader')->putJson($this->url("delivery/articles/$piece->id"), ['title' => 'B', 'body' => 'from the leader', 'revision' => $first])->assertStatus(409);
        $this->assertSame('from the writer', $piece->refresh()->content_body);
        $version = $piece->versions()->firstOrFail();
        $this->as('writer')->postJson($this->url("delivery/articles/$piece->id/versions/$version->id/restore"))->assertOk();
        $this->assertStringContainsString('one two three', $piece->refresh()->content_body);
    }

    public function test_the_client_can_ask_for_changes_and_the_ai_check_cannot_block_or_repeat(): void
    {
        $piece = $this->piece(['stage' => 'client_review']);
        $this->as('client')->postJson($this->url("portal/content/$piece->id/decision"), ['approve' => false])->assertUnprocessable();
        $this->postJson($this->url("portal/content/$piece->id/decision"), ['approve' => false, 'note' => 'Shorter please'])->assertOk()->assertJsonPath('data.status', 'Being revised');
        $this->postJson($this->url("portal/content/$piece->id/decision"), ['approve' => true])->assertUnprocessable();
        $this->act('writer', $piece, 'submit')->assertOk()->assertJsonPath('data.stage', 'tl_edit');
        // A late or repeated result from the scoring job changes nothing.
        app(DeliveryWorkflowService::class)->finishAiCheck($piece->refresh(), $piece->revision, ['categories' => ['structure' => 20]]);
        $this->assertSame(0, $piece->scores()->count());
    }

    public function test_staff_record_a_client_approval_only_with_a_note(): void
    {
        $piece = $this->piece(['stage' => 'client_review']);
        $this->act('team_leader', $piece, 'client_approve')->assertUnprocessable();
        $this->act('writer', $piece, 'client_approve', ['note' => 'x'])->assertForbidden();
        $this->act('team_leader', $piece, 'client_approve', ['note' => 'Approved by phone, 3 March'])->assertOk()->assertJsonPath('data.stage', 'approved');
    }

    public function test_writers_reach_only_their_own_delivery_work(): void
    {
        $colleague = $this->member($this->space, UserRole::Writer);
        $this->grantClientAccess($colleague, $this->account);
        $piece = $this->piece(['title' => 'Not theirs']);
        $this->actingAs($colleague)->getJson($this->url("delivery/articles/$piece->id"))->assertNotFound();
        $this->get("/bough/editor/$piece->id")->assertNotFound();
        $this->getJson($this->url("clients/{$this->account->id}/articles/$piece->id"))->assertNoAccess();
        $this->assertStringNotContainsString('Not theirs', $this->getJson($this->url("clients/{$this->account->id}/articles"))->getContent());
        $this->assertSame([], $this->getJson($this->url('delivery/mine'))->assertOk()->json('data'));
        $this->as('writer')->getJson($this->url('delivery/mine'))->assertJsonPath('data.0.title', 'Not theirs');
    }

    public function test_the_action_plan_counts_dates_and_reminds_about_empty_months(): void
    {
        $this->travelTo('2026-03-11 02:00:00');
        $this->piece(['due_date' => '2026-03-10', 'title' => 'Late']);
        $this->piece(['due_date' => '2026-03-11', 'title' => 'Today']);
        $this->piece(['due_date' => '2026-03-09', 'title' => 'Done', 'stage' => 'approved']);
        $data = $this->as('team_leader')->getJson($this->url('delivery/plan?tab=overdue'))->assertOk()->json('data');
        $this->assertSame(['overdue' => 1, 'today' => 1, 'this_week' => 3, 'this_month' => 3, 'next_month' => 1, 'later' => 0, 'no_date' => 0, 'all' => 4], array_column($data['tabs'], 'count', 'key'));
        $this->assertSame(['Late'], array_column($data['rows'], 'title'));
        $this->assertSame('Task to assign more client content', $this->getJson($this->url('delivery/plan?tab=next_month'))->json('data.rows.0.title'));
        $this->as('writer')->getJson($this->url('delivery/plan'))->assertForbidden();
    }

    public function test_the_upload_queue_lists_approved_work_and_lets_an_assistant_record_it(): void
    {
        $approved = $this->piece(['stage' => 'approved', 'client_approved_at' => now(), 'title' => 'Ready to upload']);
        $this->piece(['stage' => 'client_review', 'title' => 'Not approved yet']);
        $this->as('va')->getJson($this->url('delivery/uploads'))->assertOk()
            ->assertJsonCount(1, 'data.waiting')->assertJsonPath('data.waiting.0.title', 'Ready to upload')->assertJsonPath('data.waiting.0.can_publish', true);
        $this->postJson($this->url("delivery/articles/{$approved->id}/actions/publish"), ['published_url' => 'https://acorn.example/ready'])->assertOk();
        $this->getJson($this->url('delivery/uploads'))->assertJsonCount(0, 'data.waiting')->assertJsonPath('data.live.0.url', 'https://acorn.example/ready');
        $this->as('writer')->getJson($this->url('delivery/uploads'))->assertForbidden();
    }
}
