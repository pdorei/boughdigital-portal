<?php

namespace App\Mcp\Tools\Content;

use App\Enums\McpScope;
use App\Enums\SearchIntent;
use App\Http\Requests\Content\CalendarEntryRequest;
use App\Http\Resources\ContentCalendarEntryResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ContentCalendarEntry;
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

#[Name('create_calendar_entry')]
#[Description('Plan a piece in the content calendar of a client.')]
class CreateCalendarEntry extends WorkspaceTool
{
    /** Approving, scheduling and publishing are done by a person in the portal. */
    public const STATUSES = ['planned', 'assigned', 'writing', 'cancelled'];

    public static function scope(): McpScope
    {
        return McpScope::CalendarWrite;
    }

    public function handle(Request $request, ContentCalendarService $calendar): ResponseFactory
    {
        $data = Validator::make($request->all(), ['client_id' => ['required', 'integer'], ...CalendarEntryRequest::fieldRules(creating: true), 'article_id' => ['prohibited'], 'status' => ['sometimes', Rule::in(self::STATUSES)]])->validate();
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('create', [ContentCalendarEntry::class, $client]);

        return Response::structured(['entry' => (new ContentCalendarEntryResource($calendar->create($client, $request->user(), Arr::except($data, 'client_id'), 'mcp')))->resolve()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'title' => $schema->string()->required(),
            'status' => $schema->string()->enum(self::STATUSES),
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
