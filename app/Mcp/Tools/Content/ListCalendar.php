<?php

namespace App\Mcp\Tools\Content;

use App\Enums\McpScope;
use App\Http\Resources\ContentCalendarEntryResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ContentCalendarEntry;
use App\Services\Clients\ClientService;
use App\Services\Content\ContentCalendarService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_calendar')]
#[Description('List the planned content of a client by date.')]
class ListCalendar extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::CalendarRead;
    }

    public function handle(Request $request, ClientService $clients, ContentCalendarService $calendar, TenantContext $tenant)
    {
        $data = $request->validate(['client_id' => ['required', 'integer'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'status' => ['nullable', 'string', 'max:40'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        $client = $clients->findInWorkspace($tenant->workspace(), (int) $data['client_id']);
        Gate::authorize('viewAny', [ContentCalendarEntry::class, $client]);
        $page = $calendar->list($client, $request->user(), $data);

        return Response::structured([
            'entries' => collect($page->items())->map(fn (ContentCalendarEntry $entry) => (new ContentCalendarEntryResource($entry))->resolve())->values()->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage()],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'from' => $schema->string()->description('First day, as 2027-01-31.'),
            'to' => $schema->string()->description('Last day.'),
            'status' => $schema->string(),
            'page' => $schema->integer(),
            'per_page' => $schema->integer(),
        ];
    }
}
