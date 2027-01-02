<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Models\ContentCalendarEntry;
use App\Models\InboxMessage;
use App\Models\Task;
use App\Models\UserNotification;
use App\Services\Messaging\InboxService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** From a client's message to work with an owner and a date. */
class MessageToActionPlanTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->travelTo('2026-03-11 02:00:00');
    }

    private function task(array $attributes = []): Task
    {
        return Task::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => 'Undated task', 'status' => 'backlog', 'priority' => 'normal', 'source' => 'manual', ...$attributes])->refresh();
    }

    private function entry(array $attributes = []): ContentCalendarEntry
    {
        return ContentCalendarEntry::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => 'Undated entry', 'status' => 'planned', 'content_type' => 'article', ...$attributes])->refresh();
    }

    private function newRequest(): InboxMessage
    {
        $message = app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => 'Could you add two pages about leases?']);
        $this->as('admin')->postJson($this->url("inbox/$message->id/confirm"), ['category' => 'new_request'])->assertOk();

        return $message;
    }

    private function tasksMade(): int
    {
        return DatabaseContext::forWorkspace($this->space, fn () => Task::query()->count());
    }

    /** A new request from which a person made the task, for the Team Leader and without a date. */
    private function request(): array
    {
        $message = $this->newRequest();
        $this->postJson($this->url("inbox/$message->id/decide"), ['action' => 'task', 'title' => 'Two pages about leases', 'assigned_to' => $this->people['team_leader']->id])->assertOk();

        return DatabaseContext::forWorkspace($this->space, fn () => [InboxMessage::query()->findOrFail($message->id), Task::query()->where('metadata->inbox_message_id', $message->id)->sole()]);
    }

    private function plan(string $tab, string $role = 'team_leader'): array
    {
        return $this->as($role)->getJson($this->url("delivery/plan?tab=$tab"))->assertOk()->json('data');
    }

    public function test_open_work_without_a_date_has_its_own_tab_with_a_count(): void
    {
        $this->piece(['title' => 'Undated piece']);
        $this->piece(['title' => 'Finished piece', 'stage' => 'approved']);
        $this->piece(['title' => 'Dated piece', 'due_date' => '2026-03-10']);
        $this->entry(['publish_date' => '2026-05-04']);
        $this->entry(['title' => 'Cancelled entry', 'status' => 'cancelled']);
        $this->task();
        $this->task(['title' => 'Finished task', 'status' => 'completed']);

        $data = $this->plan('no_date');
        $counts = array_column($data['tabs'], 'count', 'key');
        $this->assertSame(3, $counts['no_date']);
        $this->assertSame('No due date', array_column($data['tabs'], 'label', 'key')['no_date']);
        $this->assertSame(['Undated entry', 'Undated piece', 'Undated task'], array_column($data['rows'], 'title'));
        $this->assertSame([null, null, null], array_column($data['rows'], 'due'));
        $this->assertSame([null, null, null], array_column($data['rows'], 'flag'));
        $this->assertSame('2026-05-04', $data['rows'][0]['publish']);

        // Undated work is not overdue, and comes last under All.
        $this->assertSame(1, $counts['overdue']);
        $this->assertSame(['Undated entry', 'Undated piece', 'Undated task'], array_slice(array_column($this->plan('all')['rows'], 'title'), -3));
    }

    public function test_undated_work_of_other_clients_and_workspaces_stays_hidden(): void
    {
        $hidden = $this->client($this->space, 'birch');
        $this->task(['title' => 'Birch task', 'client_id' => $hidden->id]);
        $this->task(['title' => 'Foreign task', 'workspace_id' => $this->other->id, 'client_id' => $this->foreign->id]);

        $this->assertSame([], $this->plan('no_date')['rows']);
        $this->assertSame(['Birch task'], array_column($this->plan('no_date', 'admin')['rows'], 'title'));
        $this->assertNotContains($this->foreign->id, array_column($this->plan('no_date', 'admin')['clients'], 'value'));
    }

    public function test_a_task_is_added_and_dated_from_the_action_plan(): void
    {
        $plan = $this->plan('no_date');
        $this->assertTrue($plan['can_add_task']);
        $this->assertContains($this->people['va']->id, array_column($plan['assignees'], 'value'));
        $outsider = $this->member($this->other, UserRole::Admin);
        $this->assertNotContains($outsider->id, array_column($plan['assignees'], 'value'));

        $id = $this->postJson($this->url('tasks'), ['title' => 'Check the leases page', 'client_id' => $this->account->id])->assertCreated()->json('data.id');
        $row = $this->plan('no_date')['rows'][0];
        $this->assertSame([$id, null, true], [$row['task_id'], $row['owner'], $row['can_date']]);

        $this->patchJson($this->url("tasks/$id"), ['assigned_to' => $outsider->id])->assertUnprocessable();
        $this->patchJson($this->url("tasks/$id"), ['assigned_to' => $this->people['va']->id, 'due_date' => '2026-03-12'])->assertOk();
        $this->assertSame(0, array_column($this->plan('no_date')['tabs'], 'count', 'key')['no_date']);
        $this->assertSame([['QA VA', '2026-03-12']], array_map(fn ($row) => [$row['owner'], $row['due']], $this->plan('this_week')['rows']));
    }

    public function test_pieces_and_planned_entries_get_a_date_too(): void
    {
        $piece = $this->piece(['title' => 'Undated piece']);
        $entry = $this->entry();
        $this->assertSame([true, true], array_column($this->plan('no_date')['rows'], 'can_date'));

        $this->patchJson($this->url("delivery/articles/$piece->id/brief"), ['due_date' => '2026-03-13'])->assertOk();
        $this->patchJson($this->url("clients/{$this->account->id}/content-calendar/$entry->id"), ['due_date' => '2026-03-14', 'assigned_writer_id' => $this->people['writer']->id])->assertOk();
        $this->assertSame([['Undated piece', '2026-03-13'], ['Undated entry', '2026-03-14']], array_map(fn ($row) => [$row['title'], $row['due']], $this->plan('this_week')['rows']));
    }

    public function test_the_actions_follow_the_permissions(): void
    {
        foreach (['operations.tasks.create', 'operations.tasks.update'] as $permission) {
            DB::table('role_permissions')->where(['role' => 'team_leader', 'permission' => $permission])->delete();
        }
        $task = $this->task();
        $plan = $this->plan('no_date');
        $this->assertFalse($plan['can_add_task']);
        $this->assertSame([], $plan['assignees']);
        $this->assertFalse($plan['rows'][0]['can_date']);
        $this->patchJson($this->url("tasks/$task->id"), ['due_date' => '2026-03-12'])->assertForbidden();
        $this->postJson($this->url('tasks'), ['title' => 'No', 'client_id' => $this->account->id])->assertForbidden();
    }

    public function test_a_task_from_a_message_links_back_and_its_owner_is_asked_for_a_date(): void
    {
        [$message, $task] = $this->request();
        $this->assertSame($this->people['team_leader']->id, $task->assigned_to);

        $asked = DatabaseContext::forWorkspace($this->space, fn () => UserNotification::query()->where('event', 'task.assigned')->get());
        $this->assertSame([$this->people['team_leader']->id], $asked->pluck('user_id')->all());
        $this->assertSame("/bough/tasks?task=$task->id", $asked[0]->path);
        $this->assertStringContainsString('no due date yet', $asked[0]->text);

        $row = $this->plan('no_date')['rows'][0];
        $this->assertSame([$task->id, $message->id], [$row['task_id'], $row['message_id']]);
        $this->getJson($this->url("tasks/$task->id"))->assertOk()->assertJsonPath('data.message_id', $message->id)->assertJsonPath('data.needs_date', true);
        $this->getJson($this->url('tasks'))->assertJsonPath('data.0.message_id', $message->id);
        $this->getJson($this->url("inbox/$message->id"))->assertOk()->assertJsonPath('data.task.id', $task->id)->assertJsonPath('data.task.needs_date', true);

        $this->patchJson($this->url("tasks/$task->id"), ['due_date' => '2026-03-20'])->assertOk()->assertJsonPath('data.needs_date', false)->assertJsonPath('data.message_id', $message->id);
        $this->getJson($this->url("inbox/$message->id"))->assertJsonPath('data.task.due_date', '2026-03-20')->assertJsonPath('data.task.needs_date', false);
    }

    public function test_a_new_request_becomes_a_task_only_when_a_person_confirms_it(): void
    {
        $message = $this->newRequest();
        $this->assertSame(0, $this->tasksMade());
        $shown = $this->as('team_leader')->getJson($this->url("inbox/$message->id"))->assertOk()->assertJsonPath('data.suggestion.action', 'task')->assertJsonPath('data.suggestion.status', 'open')->assertJsonPath('data.task', null)->json('data');
        $this->assertSame(['Client request: Could you add two pages about leases?', $this->people['team_leader']->id], [$shown['suggestion']['task']['title'], $shown['suggestion']['task']['assigned_to']]);
        $this->assertCount(1, $this->getJson($this->url('inbox?to_decide=1'))->json('data'));

        $url = $this->url("inbox/$message->id/decide");
        $this->postJson($url, ['action' => 'task'])->assertJsonValidationErrors('title');
        $this->postJson($url, ['action' => 'task', 'title' => 'Leases', 'assigned_to' => $this->member($this->other, UserRole::Admin)->id])->assertJsonValidationErrors('assigned_to');
        $this->assertSame(0, $this->tasksMade(), 'A refused form leaves nothing behind.');

        $this->postJson($url, ['action' => 'task', 'title' => 'Leases', 'assigned_to' => $this->people['va']->id, 'due_date' => '2026-03-20'])->assertOk()
            ->assertJsonPath('data.task.title', 'Leases')->assertJsonPath('data.task.needs_date', false)->assertJsonPath('data.suggestion.status', 'decided')->assertJsonPath('data.suggestion.task', null)
            ->assertJsonPath('data.suggestion.decisions.0.action', 'task')->assertJsonPath('data.suggestion.decisions.0.outcome', 'confirmed');
        $this->postJson($url, ['action' => 'task', 'title' => 'Again'])->assertJsonValidationErrors('action');
        $task = DatabaseContext::forWorkspace($this->space, fn () => Task::query()->sole());
        $this->assertSame(['inbox', 'Request', $this->account->id, 'Could you add two pages about leases?', false], [$task->source, $task->task_type, $task->client_id, $task->description, (bool) $task->visible_to_client]);
        $this->assertCount(0, $this->getJson($this->url('inbox?to_decide=1'))->json('data'));
    }

    public function test_a_wrong_label_or_a_dismissed_request_leaves_no_task(): void
    {
        $wrong = $this->newRequest();
        $this->postJson($this->url("inbox/$wrong->id/confirm"), ['category' => 'question'])->assertOk()->assertJsonPath('data.suggestion', null);
        $this->postJson($this->url("inbox/$wrong->id/decide"), ['action' => 'task', 'title' => 'No'])->assertJsonValidationErrors('action');
        $dismissed = $this->newRequest();
        $this->postJson($this->url("inbox/$dismissed->id/decide"), ['action' => 'dismiss'])->assertOk()->assertJsonPath('data.suggestion.task', null);
        $this->postJson($this->url("inbox/$dismissed->id/decide"), ['action' => 'task', 'title' => 'No'])->assertJsonValidationErrors('action');
        $this->assertSame(0, $this->tasksMade());
    }

    public function test_a_task_from_before_this_step_is_not_suggested_again(): void
    {
        $message = app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => 'Hello there']);
        DatabaseContext::forWorkspace($this->space, fn () => $this->task(['source' => 'inbox', 'metadata' => ['inbox_message_id' => $message->id]]));
        $this->as('admin')->postJson($this->url("inbox/$message->id/confirm"), ['category' => 'new_request'])->assertOk()->assertJsonPath('data.suggestion', null);
        $this->assertSame(1, $this->tasksMade());
    }

    public function test_making_a_task_needs_the_permission_for_tasks(): void
    {
        $message = $this->newRequest();
        DB::table('role_permissions')->where(['role' => 'team_leader', 'permission' => 'operations.tasks.create'])->delete();
        $this->as('team_leader')->getJson($this->url("inbox/$message->id"))->assertOk()->assertJsonPath('data.suggestion.task', null);
        $this->postJson($this->url("inbox/$message->id/decide"), ['action' => 'task', 'title' => 'No'])->assertForbidden();
        $this->as('va')->postJson($this->url("inbox/$message->id/decide"), ['action' => 'task', 'title' => 'No'])->assertNoAccess();
        $this->assertSame(0, $this->tasksMade());
    }

    public function test_a_new_owner_is_asked_for_the_date_as_well(): void
    {
        [, $task] = $this->request();
        $this->as('team_leader')->patchJson($this->url("tasks/$task->id"), ['assigned_to' => $this->people['va']->id])->assertOk();
        $note = DatabaseContext::forWorkspace($this->space, fn () => UserNotification::query()->where(['event' => 'task.assigned', 'user_id' => $this->people['va']->id])->sole());
        $this->assertStringContainsString('no due date yet', $note->text);
        $this->assertSame("/bough/tasks?task=$task->id", $note->path);
    }

    public function test_the_link_to_the_message_is_only_for_people_who_may_read_it(): void
    {
        [$message, $task] = $this->request();
        DatabaseContext::forWorkspace($this->space, fn () => $task->update(['assigned_to' => $this->people['va']->id]));

        // The assistant works on the task, but does not read the inbox.
        $this->as('va')->getJson($this->url("tasks/$task->id"))->assertOk()->assertJsonPath('data.message_id', null);
        $this->getJson($this->url("inbox/$message->id"))->assertForbidden();

        // A Team Leader reads messages assigned to them, not those handed to somebody else.
        DatabaseContext::forWorkspace($this->space, fn () => InboxMessage::query()->whereKey($message->id)->update(['assigned_to' => $this->people['admin']->id]));
        $this->as('team_leader')->getJson($this->url("tasks/$task->id"))->assertOk()->assertJsonPath('data.message_id', null);
        $this->assertNull($this->plan('no_date')['rows'][0]['message_id']);
        $this->as('admin')->getJson($this->url("tasks/$task->id"))->assertJsonPath('data.message_id', $message->id);
    }

    /** @return array<string, array{0: array<string, string>, 1: bool}> */
    public static function plannedDates(): array
    {
        return [
            'only a publish date next month' => [['publish_date' => '2026-04-20'], false],
            'a due date next month' => [['due_date' => '2026-04-20'], false],
            'only a publish date this month' => [['publish_date' => '2026-03-30'], true],
            'only a publish date after next month' => [['publish_date' => '2026-05-01'], true],
            'cancelled' => [['publish_date' => '2026-04-20', 'status' => 'cancelled'], true],
            'no date at all' => [[], true],
        ];
    }

    #[DataProvider('plannedDates')]
    public function test_the_warning_about_next_month_counts_publish_dates(array $dates, bool $warns): void
    {
        $this->entry($dates);
        $this->assertSame($warns, in_array('reminder', array_column($this->plan('next_month')['rows'], 'kind'), true));
    }

    public function test_the_platform_page_gets_the_people_of_the_chosen_workspace(): void
    {
        $outsider = $this->member($this->other, UserRole::Admin);
        $this->task(['title' => 'Foreign task', 'workspace_id' => $this->other->id, 'client_id' => $this->foreign->id]);
        $plan = $this->as('owner')->getJson('/elsewhere/api/delivery/plan?tab=no_date')->assertOk()->json('data');
        $this->assertSame(['Foreign task'], array_column($plan['rows'], 'title'));
        $this->assertSame([$outsider->id], array_column($plan['assignees'], 'value'));
        $this->assertTrue($plan['can_add_task']);
    }
}
