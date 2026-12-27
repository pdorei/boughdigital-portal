<?php

namespace App\Http\Requests\Tasks;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Task;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Workspace ownership of client_id and assigned_to is checked by TaskService.
 */
class TaskRequest extends FormRequest
{
    public function rules(): array
    {
        return self::fieldRules(creating: $this->isMethod('POST'));
    }

    /** Shared with the MCP task tools. */
    public static function fieldRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'client_id' => ['nullable', 'integer'],
            'task_category_id' => ['sometimes', 'nullable', 'integer'],
            'assigned_to' => ['nullable', 'integer'],
            'status' => ['sometimes', Rule::enum(TaskStatus::class)],
            'priority' => ['sometimes', Rule::enum(TaskPriority::class)],
            'task_type' => ['sometimes', 'nullable', Rule::in(Task::TYPES)],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'visible_to_client' => ['sometimes', 'boolean'],
            'estimated_hours' => ['nullable', 'numeric', 'min:0', 'max:9999'],
        ];
    }
}
