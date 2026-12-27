<?php

namespace Tests\Feature\Security;

use App\Models\Task;
use App\Models\WorkspaceMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** A list checks every row. The answers are kept for one reading request and never longer. */
class RememberedAccessTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function tasks(int $count): void
    {
        foreach (range(1, $count) as $n) {
            Task::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => "Task $n", 'status' => 'backlog', 'priority' => 'normal', 'created_by' => $this->people['admin']->id]);
        }
    }

    private function queries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->as('team_leader')->getJson($this->url('tasks?per_page=50'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_a_longer_task_list_does_not_ask_the_database_more_often(): void
    {
        $this->tasks(2);
        $short = $this->queries();
        $this->tasks(20);
        $this->assertLessThanOrEqual($short, $this->queries());
    }

    public function test_a_lost_client_role_or_membership_counts_from_the_next_request(): void
    {
        $this->tasks(1);
        $leader = $this->people['team_leader'];
        $list = fn () => $this->as('team_leader')->getJson($this->url('tasks'));
        $list()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.can.update', true);

        DB::table('user_client_access')->where('user_id', $leader->id)->delete();
        $list()->assertOk()->assertJsonCount(0, 'data');

        WorkspaceMembership::query()->where('user_id', $leader->id)->update(['is_active' => false]);
        $list()->assertForbidden();
    }

    public function test_nothing_is_remembered_after_the_work_or_after_an_error(): void
    {
        $leader = $this->people['team_leader'];
        $remove = fn () => WorkspaceMembership::query()->where('user_id', $leader->id)->update(['is_active' => false]);
        try {
            $leader->rememberingAccess(function () use ($leader, $remove): void {
                $this->assertNotNull($leader->roleInWorkspace($this->space));
                $remove();
                throw new \RuntimeException('Stopped');
            });
        } catch (\RuntimeException) {
        }
        $this->assertNull($leader->roleInWorkspace($this->space));
        $this->assertFalse($leader->hasPermission('operations.tasks.view', $this->space));
    }
}
