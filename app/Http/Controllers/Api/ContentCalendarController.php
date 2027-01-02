<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesWorkspaceClient;
use App\Http\Controllers\Controller;
use App\Http\Requests\Content\CalendarEntryRequest;
use App\Http\Resources\ContentCalendarEntryResource;
use App\Models\ContentCalendarEntry;
use App\Services\Ai\AiService;
use App\Services\Content\CalendarExportService;
use App\Services\Content\ContentCalendarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ContentCalendarController extends Controller
{
    use ResolvesWorkspaceClient;

    private const FILTER_RULES = ['search' => ['nullable', 'string', 'max:255'], 'status' => ['nullable', 'string', 'max:40'], 'writer' => ['nullable', 'string', 'max:20'], 'pillar' => ['nullable', 'integer'], 'type' => ['nullable', 'string', 'max:60'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']];

    public function __construct(private ContentCalendarService $calendar) {}

    public function index(Request $request, string $workspace, int $client): AnonymousResourceCollection
    {
        $client = $this->workspaceClient($client);
        $this->authorize('viewAny', [ContentCalendarEntry::class, $client]);

        $filters = $request->only(['search', 'status', 'writer', 'pillar', 'type', 'from', 'to', 'page', 'per_page']);

        return ContentCalendarEntryResource::collection($this->calendar->list($client, $request->user(), $filters))->additional(['meta' => [
            'ai_available' => app(AiService::class)->isAvailable(),
            'types' => $this->calendar->typeCounts($client, $request->user(), $filters),
            'can_create' => $request->user()->can('create', [ContentCalendarEntry::class, $client]),
        ]]);
    }

    public function store(CalendarEntryRequest $request, string $workspace, int $client): ContentCalendarEntryResource
    {
        $client = $this->workspaceClient($client);
        $this->authorize('create', [ContentCalendarEntry::class, $client]);

        return new ContentCalendarEntryResource($this->calendar->create($client, $request->user(), $request->validated()));
    }

    public function show(string $workspace, int $client, int $entry): ContentCalendarEntryResource
    {
        return new ContentCalendarEntryResource($this->entry('view', $client, $entry));
    }

    public function update(CalendarEntryRequest $request, string $workspace, int $client, int $entry): ContentCalendarEntryResource
    {
        $entry = $this->entry('update', $client, $entry);

        return new ContentCalendarEntryResource($this->calendar->update($entry, $request->user(), $request->validated()));
    }

    /** Shows a planned entry to the client, or asks their Team Leader to. */
    public function release(Request $request, string $workspace, int $client, int $entry): ContentCalendarEntryResource
    {
        return new ContentCalendarEntryResource($this->calendar->showToClient($this->entry('update', $client, $entry), $request->user()));
    }

    public function destroy(Request $request, string $workspace, int $client, int $entry): Response
    {
        $this->calendar->delete($this->entry('delete', $client, $entry), $request->user());

        return response()->noContent();
    }

    /** The calendar as a file, with the filters of the page. */
    public function export(Request $request, CalendarExportService $export, string $workspace, int $client): SymfonyResponse
    {
        $client = $this->workspaceClient($client);
        $this->authorize('viewAny', [ContentCalendarEntry::class, $client]);
        $data = $request->validate(['layout' => ['required', Rule::in(array_keys(CalendarExportService::LAYOUTS))], 'format' => ['required', Rule::in(['xlsx', 'csv'])], ...self::FILTER_RULES]);

        return $export->file($client, $request->user(), $data['layout'], $data)->download("Content calendar $client->name", $data['format']);
    }

    /** The calendar as a new Google Sheet. */
    public function exportToGoogle(Request $request, CalendarExportService $export, string $workspace, int $client): JsonResponse
    {
        $client = $this->workspaceClient($client);
        $this->authorize('viewAny', [ContentCalendarEntry::class, $client]);
        $data = $request->validate(['layout' => ['required', Rule::in(array_keys(CalendarExportService::LAYOUTS))], ...self::FILTER_RULES]);

        return response()->json(['data' => ['url' => $export->sheet($client, $request->user(), $data['layout'], $data)->external_url]], 201);
    }

    private function entry(string $ability, int $clientId, int $id): ContentCalendarEntry
    {
        $entry = $this->calendar->findForClient($this->workspaceClient($clientId), $id);
        $this->authorize($ability, $entry);

        return $entry;
    }
}
