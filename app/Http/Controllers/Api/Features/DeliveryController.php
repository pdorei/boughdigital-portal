<?php

namespace App\Http\Controllers\Api\Features;

use App\Enums\DeliveryScoreCategory;
use App\Enums\SearchIntent;
use App\Enums\SocialPlatform;
use App\Models\Article;
use App\Models\ContentGeneration;
use App\Models\Task;
use App\Models\User;
use App\Services\Clients\ClientService;
use App\Services\Connectors\GoogleDocsService;
use App\Services\Connectors\WordPressService;
use App\Services\Content\ArticleLibrary;
use App\Services\Content\CalendarPlanner;
use App\Services\Content\ContentTypeService;
use App\Services\Content\WeakPieces;
use App\Services\Delivery\ActionPlanService;
use App\Services\Delivery\CollaborationService;
use App\Services\Delivery\ContentGenerator;
use App\Services\Delivery\DeliveryWorkflowService;
use App\Services\Delivery\EditorService;
use App\Services\Delivery\PieceDelivery;
use App\Services\People\WriterService;
use App\Services\Tasks\TaskService;
use App\Services\Workspaces\TeamOverviewService;
use App\Support\Routing\WorkspaceFeatures;
use App\Support\WordDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class DeliveryController extends FeatureController
{
    public function __construct(private DeliveryWorkflowService $workflow, private EditorService $editor) {}

    public function plan(Request $request, ActionPlanService $plans, TaskService $tasks): JsonResponse
    {
        return $this->data([
            ...$plans->forStaff($this->workspace(), $request->user(), (string) $request->query('tab', 'this_week'), $request->integer('client_id') ?: null),
            'can_add_task' => $request->user()->can('create', [Task::class, $this->workspace()]), 'assignees' => $tasks->assignees($this->workspace(), $request->user()),
        ]);
    }

    public function show(Request $request, string $workspace, int $article): JsonResponse
    {
        return $this->data($this->editor->show($this->editor->find($this->workspace(), $request->user(), $article), $request->user()));
    }

    public function start(Request $request, string $workspace, int $article): JsonResponse
    {
        $piece = $this->editor->find($this->workspace(), $request->user(), $article);
        $this->workflow->start($request->user(), $piece, $request->validate($this->briefRules($piece->content_type?->value)));

        return $this->show($request, $workspace, $article);
    }

    public function startEntry(Request $request, string $workspace, int $client, int $entry): JsonResponse
    {
        $found = $this->openClient($client)->calendarEntries()->findOrFail($entry);

        return $this->data(['id' => $this->workflow->startFromCalendar($request->user(), $found, $request->validate($this->briefRules($found->content_type?->value)))->id], 201);
    }

    /** What the calendar page needs to know about the chosen client. */
    public function calendar(Request $request, string $workspace, int $client): JsonResponse
    {
        $found = $this->openClient($client);
        abort_unless($request->user()->hasPermission('delivery.calendar.view', $found->workspace_id), 403);

        return $this->data([...$found->only(['id', 'name', 'slug', 'monthly_word_allowance']), 'can_create_article' => $request->user()->can('create', [Article::class, $found]),
            'writers' => User::query()->assignableToClient($found)->orderBy('name')->get(['users.id', 'name'])->map(fn (User $user) => ['value' => $user->id, 'label' => $user->name])]);
    }

    /** The keywords a client's calendar can be planned from. */
    public function research(Request $request, CalendarPlanner $planner, string $workspace, int $client): JsonResponse
    {
        return $this->data($planner->research($this->openClient($client), $request->user()));
    }

    /** Without apply nothing is saved: the answer is what would change. */
    public function planCalendar(Request $request, CalendarPlanner $planner, string $workspace, int $client): JsonResponse
    {
        return $this->data($planner->rebuild($this->openClient($client), $request->user(), $request->validate(['apply' => ['required', 'boolean']])['apply']));
    }

    public function planKeywords(Request $request, CalendarPlanner $planner, string $workspace, int $client): JsonResponse
    {
        $data = $request->validate(['keyword_ids' => ['required', 'array', 'min:1', 'max:50'], 'keyword_ids.*' => ['integer']]);

        return $this->data(['added' => $planner->addKeywords($this->openClient($client), $request->user(), $data['keyword_ids'])]);
    }

    public function brief(Request $request, string $workspace, int $article): JsonResponse
    {
        $piece = $this->editor->find($this->workspace(), $request->user(), $article);
        $this->workflow->updateBrief($request->user(), $piece, $request->validate($this->briefRules($piece->content_type?->value)));

        return $this->show($request, $workspace, $article);
    }

    public function assign(Request $request, string $workspace, int $article): JsonResponse
    {
        $this->workflow->assign($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), (int) $request->validate(['writer_id' => ['required', 'integer']])['writer_id']);

        return $this->show($request, $workspace, $article);
    }

    /** A Google Doc of the brief or the text, linked to the piece. */
    public function googleDoc(Request $request, GoogleDocsService $documents, string $workspace, int $article, string $kind): JsonResponse
    {
        $documents->create($this->editor->find($this->workspace(), $request->user(), $article), $request->user(), $kind);

        return $this->show($request, $workspace, $article);
    }

    /** A draft on the client's own site. Publishing stays a step for a person there. */
    public function wordpress(Request $request, WordPressService $wordpress, string $workspace, int $article): JsonResponse
    {
        return $this->data($wordpress->draft($this->editor->find($this->workspace(), $request->user(), $article), $request->user())->only(['id', 'wordpress_url']));
    }

    public function act(Request $request, string $workspace, int $article, string $action): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:5000'], 'published_url' => ['nullable', 'url:http,https', 'max:500']]);
        $this->workflow->act($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $action, $data);

        return $this->show($request, $workspace, $article);
    }

    public function save(Request $request, string $workspace, int $article): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'body' => ['present', 'nullable', 'string', 'max:500000'], 'revision' => ['required', 'integer', 'min:0']]);
        $saved = $this->workflow->saveDraft($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $data['title'], (string) $data['body'], $data['revision']);

        return $this->data(['revision' => $saved->revision, 'word_count' => $saved->word_count, 'stage' => $saved->stage?->value, 'updated_at' => $saved->updated_at?->toISOString()]);
    }

    public function ticket(Request $request, CollaborationService $collaboration, string $workspace, int $article): JsonResponse
    {
        return $this->data(['ticket' => $collaboration->ticket($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $request)]);
    }

    public function restore(Request $request, string $workspace, int $article, int $version): JsonResponse
    {
        $this->workflow->restore($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $version);

        return $this->show($request, $workspace, $article);
    }

    public function score(Request $request, string $workspace, int $article): JsonResponse
    {
        $rules = ['categories' => ['required', 'array'], 'notes' => ['nullable', 'string', 'max:5000']];
        foreach (DeliveryScoreCategory::cases() as $category) {
            $rules["categories.$category->value"] = ['required', 'integer', 'between:0,'.DeliveryScoreCategory::MAX];
        }
        $data = $request->validate($rules);
        $this->workflow->score($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $data['categories'], $data['notes'] ?? null);

        return $this->show($request, $workspace, $article);
    }

    /** The points of the review checklist the Team Leader looked at in this version. */
    public function check(Request $request, string $workspace, int $article): JsonResponse
    {
        $data = $request->validate(['points' => ['present', 'array', 'max:20'], 'points.*' => ['string', 'max:300']]);
        $this->workflow->check($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $data['points']);

        return $this->show($request, $workspace, $article);
    }

    public function template(Request $request, string $workspace, int $article): JsonResponse
    {
        $this->workflow->useTemplate($request->user(), $this->editor->find($this->workspace(), $request->user(), $article));

        return $this->show($request, $workspace, $article);
    }

    public function comment(Request $request, string $workspace, int $article): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:5000'], 'anchor' => ['nullable', 'string', 'max:500']]);
        $this->editor->comment($this->editor->find($this->workspace(), $request->user(), $article), $request->user(), $data['body'], $data['anchor'] ?? null);

        return $this->show($request, $workspace, $article);
    }

    public function resolveComment(Request $request, string $workspace, int $article, int $comment): JsonResponse
    {
        $this->editor->resolve($this->editor->find($this->workspace(), $request->user(), $article), $request->user(), $comment);

        return $this->show($request, $workspace, $article);
    }

    public function selfCheck(Request $request, string $workspace, int $article): JsonResponse
    {
        return $this->data(['text' => $this->editor->selfCheck($this->editor->find($this->workspace(), $request->user(), $article), $request->user())]);
    }

    /** Claude writes the brief or the draft in the background. */
    public function generate(Request $request, ContentGenerator $generator, string $workspace, int $article, string $kind): JsonResponse
    {
        $replace = $request->boolean('replace');

        return $this->data($generator->show($generator->request($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $kind, $replace)), 202);
    }

    public function posts(Request $request, ContentGenerator $generator, string $workspace, int $article): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'url:http,https', 'max:2048'], 'replace' => ['sometimes', 'boolean']]);

        return $this->data($generator->show($generator->requestPosts($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $data['url'], (bool) ($data['replace'] ?? false))), 202);
    }

    public function planPosts(Request $request, string $workspace, int $article): JsonResponse
    {
        $data = $request->validate(['dates' => ['present', 'array:'.implode(',', array_column(SocialPlatform::cases(), 'value'))], 'dates.*' => ['nullable', 'date_format:Y-m-d']]);
        $this->workflow->planPosts($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $data['dates']);

        return $this->show($request, $workspace, $article);
    }

    public function briefEntry(Request $request, ContentGenerator $generator, string $workspace, int $client, int $entry): JsonResponse
    {
        return $this->data($generator->show($generator->briefForEntry($request->user(), $this->openClient($client)->calendarEntries()->findOrFail($entry), $request->boolean('replace'))), 202);
    }

    public function generation(Request $request, ContentGenerator $generator, string $workspace, int $generation): JsonResponse
    {
        $found = ContentGeneration::query()->whereBelongsTo($this->workspace())->findOrFail($generation);
        $this->openClient($found->client_id);
        if ($found->article_id) {
            $this->editor->find($this->workspace(), $request->user(), $found->article_id);
        }
        abort_unless($found->user_id === $request->user()->id || $request->user()->hasPermission('delivery.workflow.manage', $this->workspace()), 404);

        return $this->data($generator->show($found));
    }

    /** The last content plan Claude proposed for this client, until it is accepted. */
    public function proposedPlan(Request $request, ContentGenerator $generator, CalendarPlanner $planner, string $workspace, int $client): JsonResponse
    {
        $found = $this->openClient($client);
        $planner->authorize($found, $request->user());
        $last = ContentGeneration::query()->whereBelongsTo($found)->where('kind', 'plan')->latest('id')->first();

        return $this->data($last ? $generator->show($last) : null);
    }

    public function requestPlan(Request $request, ContentGenerator $generator, string $workspace, int $client): JsonResponse
    {
        $options = $request->validate(['months' => ['required', 'integer', 'between:1,3'], 'pieces' => ['nullable', 'integer', 'between:1,40'], 'notes' => ['nullable', 'string', 'max:2000']]);

        return $this->data($generator->show($generator->requestPlan($request->user(), $this->openClient($client), $options)), 202);
    }

    public function acceptPlan(Request $request, CalendarPlanner $planner, ContentTypeService $types, string $workspace, int $client): JsonResponse
    {
        $data = $request->validate([
            'generation_id' => ['nullable', 'integer'], 'replace' => ['required', 'boolean'], 'pieces' => ['required', 'array', 'min:1', 'max:120'],
            'pieces.*.title' => ['required', 'string', 'max:255'], 'pieces.*.keyword' => ['required', 'string', 'max:200', 'distinct:ignore_case'], 'pieces.*.secondary_keywords' => ['nullable', 'array', 'max:20'], 'pieces.*.secondary_keywords.*' => ['string', 'max:200'],
            'pieces.*.topic' => ['nullable', 'string', 'max:120'], 'pieces.*.pillar' => ['nullable', 'string', 'max:255'], 'pieces.*.intent' => ['nullable', Rule::enum(SearchIntent::class)],
            'pieces.*.content_type' => ['required', Rule::in($types->keys($this->workspace()))], 'pieces.*.due' => ['nullable', 'date_format:Y-m-d'], 'pieces.*.angle' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->data($planner->accept($this->openClient($client), $request->user(), $data['pieces'], $data['replace'], $data['generation_id'] ?? null));
    }

    public function aiScore(Request $request, string $workspace, int $article): JsonResponse
    {
        $this->workflow->requestAiScore($request->user(), $this->editor->find($this->workspace(), $request->user(), $article));

        return $this->data(['queued' => true], 202);
    }

    public function restoreBrief(Request $request, string $workspace, int $article, int $version): JsonResponse
    {
        $this->workflow->restoreBrief($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $version);

        return $this->show($request, $workspace, $article);
    }

    public function askClient(Request $request, string $workspace, int $article): JsonResponse
    {
        $this->workflow->askForData($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $request->validate(['questions' => ['required', 'string', 'max:5000']])['questions']);

        return $this->show($request, $workspace, $article);
    }

    public function deliver(Request $request, PieceDelivery $delivery, string $workspace, int $article): JsonResponse
    {
        $method = $request->validate(['method' => ['required', Rule::in(ClientService::DELIVERY_METHODS)]])['method'];
        $message = $delivery->deliver($request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $method);

        return response()->json([...$this->show($request, $workspace, $article)->getData(true), 'message' => $message]);
    }

    public function worklist(Request $request): JsonResponse
    {
        return $this->data($this->editor->worklist($this->workspace(), $request->user()));
    }

    public function match(Request $request, string $workspace, int $article, WriterService $writers): JsonResponse
    {
        $found = $this->editor->find($this->workspace(), $request->user(), $article);

        return $this->data($writers->match($this->workspace(), $request->user(), $found->client->industry, $found->content_type?->value, $found->client, $found->word_target));
    }

    public function team(Request $request, TeamOverviewService $overview): JsonResponse
    {
        return $this->data($overview->team($this->workspace(), $request->user()));
    }

    public function pieces(Request $request): JsonResponse
    {
        return $this->page($this->editor->pieces($this->workspace(), $request->user(), $request->query()), $this->editor->row(...));
    }

    /** Scored pieces over every client this person may open. */
    public function library(Request $request, ArticleLibrary $library): JsonResponse
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:200'], 'industry' => ['nullable', 'string', 'max:120'], 'score' => ['nullable', 'integer', 'between:0,100'], 'writer_id' => ['nullable', 'integer'], 'published' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer'], 'per_page' => ['nullable', 'integer']]);

        return $this->page($library->search($this->workspace(), $request->user(), $filters), $library->row(...), ['choices' => $library->choices($this->workspace(), $request->user())]);
    }

    public function useExample(Request $request, ArticleLibrary $library, string $workspace, int $article, int $proposal): JsonResponse
    {
        $library->useInProposal($this->workspace(), $request->user(), $this->editor->find($this->workspace(), $request->user(), $article), $proposal, $request->validate(['use' => ['required', 'boolean']])['use']);

        return $this->data(null);
    }

    public function weak(Request $request, WeakPieces $weak): JsonResponse
    {
        return $this->data($weak->for($this->workspace(), $request->user()));
    }

    /** The piece as a Word file, for clients who want it delivered that way. */
    public function word(Request $request, string $workspace, int $article): Response
    {
        $piece = $this->editor->find($this->workspace(), $request->user(), $article);

        return (new WordDocument)->heading($piece->title)->piece((string) $piece->content_body)->download($piece->title);
    }

    public function contentTypes(Request $request, ContentTypeService $types): JsonResponse
    {
        abort_unless($request->user()->hasPermission('workspace.settings.view', $this->workspace()) || WorkspaceFeatures::canOpen($request->user(), $this->workspace(), 'content-types'), 403);

        return response()->json(['data' => $types->all($this->workspace()), 'delivery_methods' => ClientService::DELIVERY_METHODS]);
    }

    public function saveContentType(Request $request, ContentTypeService $types, string $workspace, ?string $type = null): JsonResponse
    {
        $types->save($this->workspace(), $request->user(), $request->validate([
            'name' => ['required', 'string', 'max:80'], 'brief' => ['nullable', 'string', 'max:5000'], 'steps' => ['nullable', 'string', 'max:5000'], 'delivered_as' => ['nullable', 'string', 'max:200'], 'quality_check' => ['nullable', 'string', 'max:5000'], 'is_active' => ['required', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'], 'rules' => ['sometimes', 'array:'.implode(',', array_keys(ContentTypeService::RULES))],
            'rules.required_brief' => ['sometimes', 'array', 'list'], 'rules.required_brief.*' => [Rule::in([...ContentTypeService::BRIEF_PARTS, ...ContentTypeService::BRIEF_FACTS])], 'rules.brief_template' => ['sometimes', 'array:'.implode(',', ContentTypeService::BRIEF_PARTS)], 'rules.brief_template.*' => ['nullable', 'string', 'max:5000'],
            'rules.article_template' => ['sometimes', 'nullable', 'string', 'max:50000'], 'rules.quality_prompt' => ['sometimes', 'nullable', 'string', 'max:5000'], 'rules.checklist' => ['sometimes', 'array', 'list', 'max:20'], 'rules.checklist.*' => ['string', 'max:300'],
            'rules.ai_check' => ['sometimes', 'boolean'], 'rules.client_review' => ['sometimes', 'boolean'], 'rules.va_upload' => ['sometimes', 'boolean'], 'rules.delivery_methods' => ['sometimes', 'array', 'list'], 'rules.delivery_methods.*' => [Rule::in(ClientService::DELIVERY_METHODS)],
            'rules.publish_needs' => ['sometimes', 'array', 'list'], 'rules.publish_needs.*' => [Rule::in(array_keys(ContentTypeService::PUBLISH_NEEDS))],
        ]), $type);

        return $this->contentTypes($request, $types);
    }

    public function uploads(Request $request): JsonResponse
    {
        return $this->data($this->editor->uploads($this->workspace(), $request->user()));
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->data($this->editor->assignments($this->workspace(), $request->user()));
    }

    private function briefRules(?string $type = null): array
    {
        return [
            'content_type' => ['sometimes', 'nullable', Rule::in(app(ContentTypeService::class)->keys($this->workspace(), $type))], 'word_target' => ['sometimes', 'nullable', 'integer', 'between:1,100000'], 'due_date' => ['sometimes', 'nullable', 'date'],
            'primary_keyword' => ['sometimes', 'nullable', 'string', 'max:255'], 'expected_volume' => ['sometimes', 'nullable', 'integer', 'between:0,2000000000'],
            'brief_doc_url' => ['sometimes', 'nullable', 'url:https', 'max:2048'], 'draft_doc_url' => ['sometimes', 'nullable', 'url:https', 'max:2048'], 'secondary_keywords' => ['sometimes', 'array', 'max:50'], 'secondary_keywords.*' => ['string', 'max:255'],
            'brief' => ['sometimes', 'array'], 'brief.summary' => ['nullable', 'string', 'max:10000'], 'brief.audience' => ['nullable', 'string', 'max:2000'], 'brief.tone' => ['nullable', 'string', 'max:500'], 'brief.outline' => ['nullable', 'string', 'max:20000'], 'brief.links' => ['nullable', 'string', 'max:5000'], 'brief.information_gain' => ['nullable', 'string', 'max:5000'], 'brief.client_data' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
