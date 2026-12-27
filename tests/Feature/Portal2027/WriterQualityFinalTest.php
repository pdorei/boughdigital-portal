<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Jobs\People\CheckWriters;
use App\Models\ArticleScore;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\Tenancy\DatabaseContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Framework 09: tiers, the next step, texts that a person sends, and the writer of the month. */
class WriterQualityFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function scored(int $score, CarbonImmutable $at, ?User $writer = null, array $piece = []): void
    {
        $article = $this->piece(['title' => "Piece of $score", 'stage' => 'approved', 'submitted_at' => $at, 'client_approved_at' => $at, 'due_date' => $at->toDateString(), 'assigned_writer_id' => ($writer ?? $this->people['writer'])->id, ...$piece]);
        ArticleScore::query()->create(['workspace_id' => $this->space->id, 'article_id' => $article->id, 'scored_by_user_id' => $this->people['team_leader']->id, 'score_type' => 'human', 'overall_score' => $score, 'tier' => 'Tier 2'])
            ->forceFill(['created_at' => $at])->saveQuietly();
    }

    private function review(string $path = ''): string
    {
        return $this->url("people/writers/{$this->people['writer']->id}/review$path");
    }

    public function test_a_fallen_average_is_noticed_once_a_month(): void
    {
        $now = CarbonImmutable::now();
        $this->scored(92, $now->subDays(120));
        $this->scored(80, $now->subDays(5));
        $this->as('team_leader')->getJson($this->review())->assertOk()->assertJsonPath('data.score', 80)->assertJsonPath('data.previous_score', 92)->assertJsonPath('data.tier', 'Tier 2')->assertJsonPath('data.step', 'score_drop');
        $this->assertNotNull($this->getJson($this->url('people/writers'))->json('data.0.next'));
        DB::table('writer_profiles')->update(['team_leader_id' => $this->people['team_leader']->id]);
        CheckWriters::dispatchSync($this->space->id);
        CheckWriters::dispatchSync($this->space->id);
        $told = UserNotification::query()->where('event', 'writer.score_drop')->pluck('user_id');
        $this->assertEqualsCanonicalizing([$this->people['team_leader']->id, $this->people['admin']->id, $this->people['owner']->id], $told->all());
    }

    public function test_three_months_without_work_and_low_scores_get_their_own_step(): void
    {
        $now = CarbonImmutable::now();
        $this->scored(88, $now->subDays(110));
        $this->as('admin')->getJson($this->review())->assertJsonPath('data.step', 'no_work');
        $this->scored(58, $now->subDays(2));
        $this->getJson($this->review())->assertJsonPath('data.tier', 'Tier 4')->assertJsonPath('data.step', 'score_drop');
        DB::table('article_scores')->where('overall_score', 88)->delete();
        $this->getJson($this->review())->assertJsonPath('data.step', 'single_article');
    }

    public function test_a_person_completes_the_text_sends_it_and_marks_it(): void
    {
        $now = CarbonImmutable::now();
        $this->scored(65, $now->subDays(3));
        $article = DB::table('articles')->value('id');
        $draft = $this->as('team_leader')->getJson($this->review("/draft?kind=single_article&article_id=$article"))->assertOk()->json('data');
        $this->assertSame("Feedback on your recent {$this->account->name} content", $draft['subject']);
        $this->assertStringContainsString('titled “Piece of 65”', $draft['message']);
        $this->assertStringContainsString('<ISSUE 1>', $draft['message']);
        $this->assertStringContainsString('QA Team Leader', $draft['message']);
        $this->assertSame(0, DB::table('writer_steps')->count());

        $step = $this->postJson($this->review(), ['kind' => 'single_article', 'article_id' => $article, ...$draft, 'note' => 'Second time this month'])->assertCreated()->json('data.steps.0');
        $this->assertSame('<ISSUE 1>', $step['open']);
        $this->postJson($this->review("/{$step['id']}/sent"))->assertUnprocessable()->assertJsonValidationErrors('message');
        $text = preg_replace('/<[A-Z0-9 ]+>/', 'the outline', $draft['message']);
        $this->patchJson($this->review("/{$step['id']}"), ['subject' => $draft['subject'], 'message' => $text, 'note' => 'Second time this month'])->assertOk();
        $this->postJson($this->review("/{$step['id']}/sent"))->assertOk()->assertJsonPath('data.steps.0.can_send', false);
        $this->patchJson($this->review("/{$step['id']}"), ['subject' => 'x', 'message' => 'y'])->assertUnprocessable();
        // Nothing went to the writer by itself.
        $this->assertSame(0, UserNotification::query()->where('user_id', $this->people['writer']->id)->count());
        $this->assertSame(0, DB::table('outbox_messages')->count());

        $this->travel(5)->days();
        $this->scored(62, CarbonImmutable::now()->subDay());
        $this->getJson($this->review())->assertJsonPath('data.step', 'no_improvement');
        $this->getJson($this->review('/draft?kind=no_improvement'))->assertForbidden();
        $this->postJson($this->review(), ['kind' => 'letting_go', 'subject' => 'x', 'message' => 'y'])->assertForbidden();
        $this->as('admin')->getJson($this->review('/draft?kind=no_improvement'))->assertOk()->assertJsonFragment(['subject' => 'An update on your freelance partner status']);
    }

    public function test_the_writer_and_other_roles_never_see_the_process(): void
    {
        $this->as('admin')->postJson($this->review(), ['kind' => 'note', 'note' => 'Thinking about a release'])->assertCreated();
        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->as($role)->getJson($this->review())->assertForbidden();
            $this->postJson($this->review(), ['kind' => 'note', 'note' => 'x'])->assertForbidden();
            $this->getJson($this->url('people/writers/ranking'))->assertForbidden();
        }
        foreach (['people/me', 'notifications'] as $path) {
            $this->assertStringNotContainsString('release', $this->as('writer')->getJson($this->url($path))->assertOk()->content());
        }
        // The database hides it as well.
        $writer = $this->people['writer'];
        $seen = $this->asPortalRole(fn () => app(DatabaseContext::class)->with(['user', $writer->id, $this->space->id], fn () => DB::table('writer_steps')->count()));
        $this->assertSame(config('database.rls') ? 0 : 1, $seen);
        // A Team Leader sees only writers they share a client with, and nobody reaches another workspace.
        $stranger = $this->member($this->space, UserRole::Writer);
        $this->as('team_leader')->getJson($this->url("people/writers/$stranger->id/review"))->assertNotFound();
        $this->actingAs($this->member($this->other, UserRole::Admin))->getJson("/elsewhere/api/people/writers/$writer->id/review")->assertNotFound();
        $this->as('team_leader')->getJson($this->review())->assertOk()->assertJsonPath('data.steps.0.note', 'Thinking about a release');
    }

    public function test_the_ranking_proposes_and_an_admin_confirms_the_writer_of_the_month(): void
    {
        $second = $this->member($this->space, UserRole::Writer, ['name' => 'Bo Second']);
        $this->member($this->space, UserRole::Writer, ['name' => 'Cy Unscored']);
        $month = CarbonImmutable::now('Australia/Sydney')->startOfMonth()->subMonth();
        $this->scored(95, $month->addDays(5), null, ['word_count' => 1000]);
        $this->scored(80, $month->addDays(6), $second, ['word_count' => 500]);

        $data = $this->as('admin')->getJson($this->url('people/writers/ranking'))->assertOk()->json('data');
        $this->assertSame(['QA Writer', 'Bo Second', 'Cy Unscored'], array_column($data['rows'], 'name'));
        // Score, output and punctuality, a third each: nobody measured the results yet.
        $this->assertSame([98, 77, null], array_column($data['rows'], 'points'));
        $this->assertSame('QA Writer', $data['proposal']['name']);
        $this->assertNull($data['award']);
        $this->assertSame(0, DB::table('writer_awards')->count());

        $this->as('team_leader')->getJson($this->url('people/writers/ranking'))->assertOk()->assertJsonPath('data.proposal', null)->assertJsonCount(1, 'data.rows');
        $this->postJson($this->url('people/writers/ranking'), ['month' => $data['month'], 'writer' => $this->people['writer']->id])->assertForbidden();
        $this->as('admin')->postJson($this->url('people/writers/ranking'), ['month' => CarbonImmutable::now('Australia/Sydney')->format('Y-m'), 'writer' => $second->id])->assertUnprocessable();
        // The Admin may choose someone else, and change the choice.
        $this->postJson($this->url('people/writers/ranking'), ['month' => $data['month'], 'writer' => $second->id])->assertOk()->assertJsonPath('data.award.name', 'Bo Second');
        $this->postJson($this->url('people/writers/ranking'), ['month' => $data['month'], 'writer' => $this->people['writer']->id])->assertOk();
        $this->assertSame(1, DB::table('writer_awards')->count());
        $this->as('writer')->getJson($this->url('people/me'))->assertOk()->assertJsonPath('data.awards', [$data['month']]);
        $this->assertTrue(UserNotification::query()->where('user_id', $this->people['writer']->id)->where('event', 'writer.awarded')->exists());
        // The first choice no longer reads that they won.
        $this->assertFalse(UserNotification::query()->where('user_id', $second->id)->where('event', 'writer.awarded')->exists());
    }
}
