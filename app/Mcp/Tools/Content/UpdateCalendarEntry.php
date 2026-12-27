<?php

namespace App\Mcp\Tools\Content;

use App\Enums\McpScope;
use App\Enums\SearchIntent;
use App\Http\Requests\Content\CalendarEntryRequest;
use App\Http\Resources\ContentCalendarEntryResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Content\ContentCalendarService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_calendar_entry')]
#[Description('Change a calendar entry of a client. Only the fields you send change. Approving and publishing are done in the portal.')]
class UpdateCalendarEntry extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::CalendarWrite;
    }

    public function handle(Request $request, ContentCalendarService $calendar): ResponseFactory
    {
        $ids = $request->validate(['client_id' => ['required', 'integer'], 'entry_id' => ['required', 'integer']]);
        $entry = $calendar->findForClient($this->client((int) $ids['client_id']), (int) $ids['entry_id']);
        Gate::authorize('update', $entry);
        $data = Validator::make(Arr::except($request->all(), ['client_id', 'entry_id']), [...CalendarEntryRequest::fieldRules(false, $entry->content_type?->value), 'article_id' => ['prohibited'], 'status' => ['sometimes', Rule::in(CreateCalendarEntry::STATUSES)]])->validate();

        return Response::structured(['entry' => (new ContentCalendarEntryResource($calendar->update($entry, $request->user(), $data, 'mcp')))->resolve()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'entry_id' => $schema->integer()->required(),
            'title' => $schema->string(),
            'status' => $schema->string()->enum(CreateCalendarEntry::STATUSES),
            'target_keyword' => $schema->string(),
            'secondary_keywords' => $schema->array()->items($schema->string()),
            'content_type' => $schema->string()->description('For example article. The workspace has its own list.'),
            'search_intent' => $schema->string()->enum(SearchIntent::class),
            'due_date' => $schema->string()->description('As 2027-01-31.'),
            'publish_date' => $schema->string()->description('As 2027-01-31.'),
            'topic' => $schema->string(),
            'angle' => $schema->string(),
            'notes' => $schema->string(),
            'assigned_writer_id' => $schema->integer(),
            'content_pillar_id' => $schema->integer(),
        ];
    }
}
