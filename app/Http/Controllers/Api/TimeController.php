<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Features\FeatureController;
use App\Models\TimeEntry;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Hours on tasks and the categories they are counted under. */
class TimeController extends FeatureController
{
    public function __construct(private TimeService $time, private TaskService $tasks) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['task_id' => ['nullable', 'integer'], 'client_id' => ['nullable', 'integer'], 'month' => ['nullable', 'date_format:Y-m'], 'mine' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer'], 'per_page' => ['nullable', 'integer']]);

        return $this->page($this->time->list($this->workspace(), $request->user(), $filters), fn (TimeEntry $entry) => $this->time->present($entry, $request->user()));
    }

    public function totals(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m'], 'client_id' => ['nullable', 'integer']]);

        return $this->data($this->time->totals($this->workspace(), $request->user(), $data['month'] ?? null, isset($data['client_id']) ? (int) $data['client_id'] : null));
    }

    public function store(Request $request, string $workspace, int $task): JsonResponse
    {
        $task = $this->tasks->findInWorkspace($this->workspace(), $task);
        $this->authorize('view', $task);

        return $this->data($this->time->present($this->time->log($task, $request->user(), $request->validate(TimeService::fieldRules(creating: true))), $request->user()), 201);
    }

    public function update(Request $request, string $workspace, int $entry): JsonResponse
    {
        $entry = $this->time->find($this->workspace(), $request->user(), $entry);

        return $this->data($this->time->present($this->time->update($entry, $request->user(), $request->validate(TimeService::fieldRules(creating: false))), $request->user()));
    }

    public function destroy(Request $request, string $workspace, int $entry): JsonResponse
    {
        $this->time->delete($this->time->find($this->workspace(), $request->user(), $entry), $request->user());

        return $this->data(null);
    }

    public function categories(Request $request): JsonResponse
    {
        return $this->data($this->time->categories($this->workspace(), $request->user()));
    }

    public function saveCategory(Request $request, string $workspace, ?int $category = null): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'colour' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/']]);

        return $this->data($this->time->saveCategory($this->workspace(), $request->user(), $data, $category)->only(['id', 'name', 'colour']), $category ? 200 : 201);
    }

    public function deleteCategory(Request $request, string $workspace, int $category): JsonResponse
    {
        $this->time->deleteCategory($this->workspace(), $request->user(), $category);

        return $this->data(null);
    }
}
