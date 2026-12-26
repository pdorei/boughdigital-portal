<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;

class TaskPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user, Workspace $workspace): bool
    {
        return $user->hasPermission('operations.tasks.view', $workspace);
    }

    public function view(User $user, Task $task): bool
    {
        if (! $user->hasPermission('operations.tasks.view', $task->workspace_id)) {
            return false;
        }

        return $this->isAssignee($user, $task)
            || (int) $task->created_by === (int) $user->id
            || ($task->client_id ? $user->canAccessClient($task->client_id, $task->workspace_id) : $user->roleInWorkspace($task->workspace_id)?->canAccessAllWorkspaceClients());
    }

    public function create(User $user, Workspace $workspace): bool
    {
        return $user->hasPermission('operations.tasks.create', $workspace);
    }

    public function update(User $user, Task $task): bool
    {
        return $user->hasPermission('operations.tasks.update', $task->workspace_id) && $this->view($user, $task);
    }

    public function changeStatus(User $user, Task $task): bool
    {
        return $user->hasPermission('operations.tasks.change_status', $task->workspace_id) && $this->view($user, $task) && ($user->roleInWorkspace($task->workspace_id)?->canManageTasks() || $this->isAssignee($user, $task));
    }

    public function delete(User $user, Task $task): bool
    {
        return $user->hasPermission('operations.tasks.delete', $task->workspace_id) && $this->view($user, $task);
    }

    private function isAssignee(User $user, Task $task): bool
    {
        return (int) $task->assigned_to === (int) $user->id;
    }
}
