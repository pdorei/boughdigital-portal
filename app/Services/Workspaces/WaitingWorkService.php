<?php

namespace App\Services\Workspaces;

use App\Enums\ArticleStage;
use App\Enums\TaskStatus;
use App\Enums\WriterInvoiceStatus;
use App\Models\Article;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\InboxMessage;
use App\Models\OutboxMessage;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterInvoice;
use App\Services\Clients\TeamLeaderService;

/** What waits for one person, for the top of their home page. Steps with nothing waiting are left out. */
class WaitingWorkService
{
    public function __construct(private TeamLeaderService $leaders) {}

    /** Everything the home page counts, for the page itself and for its live updates. */
    public function dashboard(Workspace $workspace, User $user): array
    {
        $visible = fn (string $model) => $model::query()->whereBelongsTo($workspace)->visibleTo($user, $workspace);

        return [
            'waiting' => $this->for($workspace, $user),
            'stats' => [
                'clients' => $visible(Client::class)->count(),
                'open_tasks' => $visible(Task::class)->where('status', '!=', TaskStatus::Completed)->count(),
                'my_open_tasks' => $visible(Task::class)->where('assigned_to', $user->id)->where('status', '!=', TaskStatus::Completed)->count(),
                'documents' => $visible(ClientDocument::class)->count(),
            ],
        ];
    }

    /** @return array<string, int> page => how much waits there for this person, for the menu */
    public function badges(Workspace $workspace, User $user): array
    {
        $counts = [];
        foreach ($this->for($workspace, $user) as $row) {
            [$page, $query] = explode('?', $row['path'].'?', 2);
            // Messages to decide on are also messages to answer.
            if (in_array($page, ['inbox', 'my-work', 'uploads'], true) && ! str_starts_with($query, 'to_decide')) {
                $counts[$page] = ($counts[$page] ?? 0) + $row['count'];
            }
        }

        return $counts;
    }

    /** @return list<array{label: string, count: int, path: string}> */
    public function for(Workspace $workspace, User $user): array
    {
        $can = fn (string $permission) => $user->hasPermission($permission, $workspace);
        $clients = Client::query()->visibleTo($user, $workspace)->select('clients.id');
        $pieces = fn () => Article::query()->whereBelongsTo($workspace)->whereIn('client_id', $clients);
        $rows = [];

        if ($user->roleInWorkspace($workspace)?->canManageWorkspace() && $can('workspace.clients.view')) {
            $rows[] = ['Active clients without a Team Leader', $this->leaders->missingCount($workspace), 'clients?team_leader=missing'];
        }
        if ($can('inbox.outbox.approve')) {
            $rows[] = ['Client emails to approve', OutboxMessage::query()->whereBelongsTo($workspace)->toApprove()->whereHas('client', fn ($q) => $q->where('team_leader_id', $user->id))->count(), 'inbox?tab=outbox'];
        }
        if ($user->isSuperAdmin()) {
            $rows[] = ['Invoice reminders to approve first', OutboxMessage::query()->whereBelongsTo($workspace)->toApproveFirst()->count(), 'inbox?tab=outbox'];
        }
        if ($can('delivery.workflow.manage')) {
            $rows[] = ['Pieces to edit and score', $pieces()->where('stage', ArticleStage::TlEdit)->count(), 'action-plans?tab=all'];
        }
        if ($can('people.profile.view')) {
            $rows[] = ['Pieces to write or revise', $pieces()->where('assigned_writer_id', $user->id)->whereIn('stage', ArticleStage::writerEditable())->count(), 'my-work'];
        }
        if ($can('delivery.uploads.record')) {
            $rows[] = ['Approved pieces to upload', $pieces()->whereIn('stage', [ArticleStage::Approved, ArticleStage::Delivered])->count(), 'uploads'];
        }
        if ($can('inbox.messages.view')) {
            $rows[] = ['Client messages waiting for a decision', InboxMessage::query()->whereBelongsTo($workspace)->where('assigned_to', $user->id)->where('suggestion_status', 'open')->whereIn('client_id', $clients)->count(), 'inbox?to_decide=1'];
            $rows[] = ['Messages to answer', InboxMessage::query()->whereBelongsTo($workspace)->where('assigned_to', $user->id)->where('status', 'open')->where(fn ($q) => $q->whereNull('client_id')->orWhereIn('client_id', $clients))->count(), 'inbox'];
        }
        if ($can('money.writer_invoices.review')) {
            $rows[] = ['Writer invoices to check', WriterInvoice::query()->whereBelongsTo($workspace)->whereNotNull('storage_path')->whereIn('status', [WriterInvoiceStatus::Matched, WriterInvoiceStatus::Check])->count(), 'accounting?tab=writers'];
        }

        return array_values(array_map(fn ($row) => array_combine(['label', 'count', 'path'], $row), array_filter($rows, fn ($row) => $row[1] > 0)));
    }
}
