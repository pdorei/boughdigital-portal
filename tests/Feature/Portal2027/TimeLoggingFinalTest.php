<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Models\Task;
use App\Models\TimeEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Hours on tasks: who logs, changes and sees them, and the totals. */
class TimeLoggingFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private Task $task;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->today = now('Australia/Sydney')->toDateString();
        $this->task = Task::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => 'Fix titles', 'status' => 'backlog', 'priority' => 'normal', 'source' => 'manual', 'assigned_to' => $this->people['va']->id, 'created_by' => $this->people['admin']->id]);
    }

    private function log(string $role, float $hours, ?string $day = null)
    {
        return $this->as($role)->postJson($this->url("tasks/{$this->task->id}/time"), ['hours' => $hours, 'worked_on' => $day ?? $this->today, 'notes' => 'Page titles']);
    }

    public function test_people_log_and_change_only_their_own_hours(): void
    {
        $id = $this->log('va', 1.5)->assertCreated()->assertJsonPath('data.hours', 1.5)->assertJsonPath('data.can.update', true)->json('data.id');
        $this->patchJson($this->url("time-entries/$id"), ['hours' => 2])->assertOk()->assertJsonPath('data.hours', 2);
        $this->log('writer', 1)->assertCreated();
        $this->as('writer')->patchJson($this->url("time-entries/$id"), ['hours' => 9])->assertNotFound();
        $this->getJson($this->url('time-entries'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.person', 'QA Writer');
        // A Team Leader sees the hours of others and leaves them as they are.
        $this->as('team_leader')->getJson($this->url("time-entries?task_id={$this->task->id}"))->assertJsonCount(2, 'data');
        $this->patchJson($this->url("time-entries/$id"), ['hours' => 9])->assertForbidden();
        $this->deleteJson($this->url("time-entries/$id"))->assertForbidden();
        $this->as('va')->deleteJson($this->url("time-entries/$id"))->assertOk();
        $this->assertSame(1, TimeEntry::query()->count());
        $this->assertDatabaseHas('activity_log', ['action' => 'time_entry.deleted']);
    }

    public function test_wrong_hours_and_wrong_people_are_refused(): void
    {
        $this->log('va', 0)->assertUnprocessable();
        $this->log('va', 25)->assertUnprocessable();
        $this->log('va', 1, now('Australia/Sydney')->addDay()->toDateString())->assertUnprocessable()->assertJsonValidationErrors('worked_on');
        $this->log('va', 20)->assertCreated();
        $this->log('va', 5)->assertUnprocessable()->assertJsonValidationErrors('hours');
        foreach (['client', 'sales'] as $role) {
            $this->log($role, 1)->assertForbidden();
            $this->getJson($this->url('time-entries'))->assertForbidden();
            $this->getJson($this->url('time-totals'))->assertForbidden();
        }
        $stranger = $this->member($this->space, UserRole::Va);
        $this->actingAs($stranger)->postJson($this->url("tasks/{$this->task->id}/time"), ['hours' => 1, 'worked_on' => $this->today])->assertStatus(config('database.rls') ? 404 : 403);
        $this->actingAs($this->member($this->other, UserRole::Admin))->postJson("/elsewhere/api/tasks/{$this->task->id}/time", ['hours' => 1, 'worked_on' => $this->today])->assertNotFound();
        $this->assertSame(1, TimeEntry::query()->count());
    }

    public function test_totals_by_client_category_and_month_without_any_money(): void
    {
        $category = $this->as('admin')->postJson($this->url('task-categories'), ['name' => 'Technical', 'colour' => '#3366cc'])->assertCreated()->json('data.id');
        $this->patchJson($this->url("tasks/{$this->task->id}"), ['task_category_id' => $category])->assertOk()->assertJsonPath('data.category.name', 'Technical');
        $month = now('Australia/Sydney')->startOfMonth();
        $this->log('va', 3, $month->toDateString())->assertCreated();
        $this->log('writer', 1, $month->toDateString())->assertCreated();
        $this->log('va', 2, $month->copy()->subMonth()->toDateString())->assertCreated();

        $totals = $this->as('admin')->getJson($this->url('time-totals'))->assertOk()->json('data');
        $this->assertEquals(4, $totals['hours']);
        $this->assertEquals(['label' => $this->account->name, 'hours' => 4], $totals['clients'][0]);
        $this->assertEquals(['label' => 'Technical', 'colour' => '#3366cc', 'hours' => 4], $totals['categories'][0]);
        $this->assertEquals(['QA VA', 'QA Writer'], array_column($totals['people'], 'label'));
        $this->assertEquals([2, 4], array_column(array_slice($totals['months'], -2), 'hours'));
        $own = $this->as('va')->getJson($this->url('time-totals'))->assertOk();
        $this->assertEquals(3, $own->json('data.hours'));
        $this->assertSame([], $own->json('data.people'));
        foreach (['rate', 'cost', 'amount', 'price'] as $word) {
            $this->assertStringNotContainsString($word, json_encode($totals));
        }
        $this->as('admin')->getJson($this->url("time-totals?client_id={$this->foreign->id}"))->assertJsonPath('data.hours', 0);
    }

    public function test_only_admins_manage_categories_and_used_ones_stay(): void
    {
        foreach (['team_leader', 'writer', 'va', 'sales', 'client'] as $role) {
            $this->as($role)->postJson($this->url('task-categories'), ['name' => 'SEO', 'colour' => '#3366cc'])->assertForbidden();
        }
        $id = $this->as('admin')->postJson($this->url('task-categories'), ['name' => 'SEO', 'colour' => '#3366cc'])->assertCreated()->json('data.id');
        $this->postJson($this->url('task-categories'), ['name' => 'seo', 'colour' => '#000000'])->assertUnprocessable();
        $this->postJson($this->url('task-categories'), ['name' => 'Bad', 'colour' => 'red;'])->assertUnprocessable();
        $this->patchJson($this->url("task-categories/$id"), ['name' => 'Search', 'colour' => '#112233'])->assertOk()->assertJsonPath('data.name', 'Search');
        $this->as('va')->getJson($this->url('task-categories'))->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->member($this->other, UserRole::Admin))->patchJson("/elsewhere/api/task-categories/$id", ['name' => 'Taken', 'colour' => '#112233'])->assertNotFound();
        $this->as('admin')->patchJson($this->url("tasks/{$this->task->id}"), ['task_category_id' => $id])->assertOk();
        $this->deleteJson($this->url("task-categories/$id"))->assertUnprocessable();
        $this->patchJson($this->url("tasks/{$this->task->id}"), ['task_category_id' => null])->assertOk();
        $this->deleteJson($this->url("task-categories/$id"))->assertOk();
        $foreign = DB::table('task_categories')->insertGetId(['workspace_id' => $this->other->id, 'name' => 'Theirs', 'created_at' => now(), 'updated_at' => now()]);
        $this->patchJson($this->url("tasks/{$this->task->id}"), ['task_category_id' => $foreign])->assertUnprocessable();
    }
}
