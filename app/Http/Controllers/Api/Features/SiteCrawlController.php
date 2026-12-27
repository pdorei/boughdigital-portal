<?php

namespace App\Http\Controllers\Api\Features;

use App\Models\ClientCompetitor;
use App\Models\Task;
use App\Services\Audits\CrawlReader;
use App\Services\Audits\CrawlRules;
use App\Services\Audits\SiteCrawlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class SiteCrawlController extends FeatureController
{
    public function __construct(private SiteCrawlService $crawls) {}

    public function index(Request $request, string $workspace, int $client): JsonResponse
    {
        $found = $this->openClient($client);
        $user = $request->user();

        return response()->json(['data' => $this->crawls->list($found, $user)->map($this->crawls->row(...))->values(), 'competitors' => $found->competitors()->orderBy('competitor_name')->get(['id', 'competitor_name'])->map(fn (ClientCompetitor $row) => ['value' => $row->id, 'label' => $row->competitor_name]), 'can' => [
            'upload' => $user->hasPermission('reporting.performance.update', $this->workspace()), 'tasks' => $user->can('create', [Task::class, $this->workspace()]),
        ]]);
    }

    public function store(Request $request, string $workspace, int $client): JsonResponse
    {
        $found = $this->openClient($client);
        $data = $request->validate([
            'file' => ['required', File::types(['csv', 'txt'])->extensions(['csv', 'txt'])->max(CrawlReader::MAX_KILOBYTES)], 'crawled_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'], 'competitor_id' => ['nullable', 'integer'],
        ]);

        return $this->data($this->crawls->row($this->crawls->upload($found, $request->user(), $data['file'], $data['crawled_on'], $data['competitor_id'] ?? null)), 201);
    }

    public function show(Request $request, string $workspace, int $client, int $crawl): JsonResponse
    {
        return $this->data($this->crawls->show($this->crawls->find($this->openClient($client), $request->user(), $crawl)));
    }

    public function pages(Request $request, string $workspace, int $client, int $crawl): JsonResponse
    {
        $found = $this->crawls->find($this->openClient($client), $request->user(), $crawl);
        $data = $request->validate(['issue' => ['required', Rule::in(array_keys(CrawlRules::all()))], 'page' => ['nullable', 'integer', 'min:1']]);

        return $this->page($this->crawls->pages($found, $data['issue'], $data), fn ($page) => $page->only(['id', 'url', 'status_code', 'title', 'words']));
    }

    public function tasks(Request $request, string $workspace, int $client, int $crawl): JsonResponse
    {
        $found = $this->crawls->find($this->openClient($client), $request->user(), $crawl);
        $data = $request->validate(['issues' => ['required', 'array', 'min:1', 'max:30'], 'issues.*' => [Rule::in(array_keys(CrawlRules::all()))], 'assigned_to' => ['nullable', 'integer'], 'due_date' => ['nullable', 'date_format:Y-m-d']]);
        $made = $this->crawls->createTasks($found, $request->user(), $data['issues'], $data);

        return $this->data([...$this->crawls->show($found->refresh()), 'created' => $made], 201);
    }

    public function destroy(Request $request, string $workspace, int $client, int $crawl): JsonResponse
    {
        $this->crawls->delete($this->crawls->find($this->openClient($client), $request->user(), $crawl), $request->user());

        return $this->index($request, $workspace, $client);
    }
}
