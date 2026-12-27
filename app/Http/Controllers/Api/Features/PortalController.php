<?php

namespace App\Http\Controllers\Api\Features;

use App\Http\Requests\Documents\StoreDocumentRequest;
use App\Models\Client;
use App\Services\Clients\ImmersionService;
use App\Services\Delivery\ActionPlanService;
use App\Services\Documents\DocumentService;
use App\Services\Portal\ClientPortalService;
use App\Services\Reporting\PerformanceService;
use App\Services\Reporting\SurveyService;
use App\Services\Workspaces\WorkspaceStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class PortalController extends FeatureController
{
    public function __construct(private ClientPortalService $portal) {}

    public function overview(Request $request): JsonResponse
    {
        $client = $this->client($request, 'portal.overview.view');

        return $this->data([...$this->portal->overview($client), 'clients' => ClientPortalService::clientsOf($this->workspace(), $request->user())->get(['clients.id', 'clients.name'])->map(fn ($row) => ['value' => $row->id, 'label' => $row->name])]);
    }

    /** A known keyword by its number, or a new one by its text. */
    public function chooseKeyword(Request $request, PerformanceService $performance): JsonResponse
    {
        $client = $this->client($request, 'portal.keywords.update');
        $data = $request->validate(['id' => ['nullable', 'integer', 'required_without:keyword'], 'keyword' => ['nullable', 'string', 'max:200', 'required_without:id'], 'follow' => ['required', 'boolean']]);
        $performance->chooseAsClient($client, $request->user(), $data['id'] ?? null, $data['keyword'] ?? null, $data['follow']);

        return $this->data($performance->dashboard($client));
    }

    public function content(Request $request): JsonResponse
    {
        return $this->data($this->portal->content($this->client($request, 'portal.content.view')));
    }

    public function piece(Request $request, string $workspace, int $article): JsonResponse
    {
        return $this->data($this->portal->show($this->client($request, 'portal.content.view'), $article));
    }

    public function decide(Request $request, string $workspace, int $article): JsonResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:5000']]);

        return $this->data($this->portal->decide($this->client($request, 'portal.content.approve'), $request->user(), $article, $data['approve'], $data['note'] ?? null));
    }

    public function plan(Request $request, ActionPlanService $plans): JsonResponse
    {
        return $this->data($plans->forClient($this->client($request, 'portal.action_plan.view')));
    }

    public function requests(Request $request): JsonResponse
    {
        return $this->data($this->portal->requests($this->client($request, 'portal.requests.view')));
    }

    public function createRequest(Request $request): JsonResponse
    {
        $client = $this->client($request, 'portal.requests.create');
        $this->portal->request($client, $request->user(), $request->validate(['body' => ['required', 'string', 'max:5000']])['body']);

        return $this->data($this->portal->requests($client), 201);
    }

    public function history(Request $request): JsonResponse
    {
        return $this->data($this->portal->history($this->client($request, 'portal.ask.view'), $request->user()));
    }

    public function ask(Request $request): JsonResponse
    {
        $question = $request->validate(['question' => ['required', 'string', 'max:1000']])['question'];

        return $this->data($this->portal->ask($this->client($request, 'portal.ask.view'), $request->user(), $question));
    }

    public function survey(Request $request): JsonResponse
    {
        return $this->data($this->portal->survey($this->client($request, 'portal.surveys.view')));
    }

    public function respond(Request $request, SurveyService $surveys): JsonResponse
    {
        $rules = ['nps' => ['required', 'integer', 'between:0,10'], 'answers' => ['required', 'array'], 'comment' => ['nullable', 'string', 'max:5000']];
        foreach (array_keys(SurveyService::QUESTIONS) as $key) {
            $rules["answers.$key"] = ['required', Rule::in(array_keys(SurveyService::ANSWERS))];
        }
        $client = $this->client($request, 'portal.surveys.respond');
        $data = $request->validate($rules);
        $surveys->respond($client, $request->user(), [...$data, 'answers' => array_intersect_key($data['answers'], SurveyService::QUESTIONS)]);

        return $this->data($this->portal->survey($client));
    }

    public function reports(Request $request): JsonResponse
    {
        return $this->reportList($request, $this->client($request, 'portal.reports.view'));
    }

    /** A file from the client. The type is read from the content, and it is only ever offered as a download. */
    public function upload(Request $request, DocumentService $documents): JsonResponse
    {
        $client = $this->client($request, 'portal.documents.upload');
        $data = $request->validate(['file' => StoreDocumentRequest::fileRules(), 'title' => ['nullable', 'string', 'max:200']]);
        $documents->receive($client, $request->user(), $data['file'], $data['title'] ?? null);

        return $this->reportList($request, $client, 201);
    }

    /** Our questions about their business, open to the client with the same switch as files. */
    public function questionnaire(Request $request, ImmersionService $immersion): JsonResponse
    {
        $client = $this->client($request, 'portal.documents.upload');
        abort_unless($client->allow_uploads, 403);

        return $this->data($immersion->show($client, forClient: true));
    }

    public function answerQuestionnaire(Request $request, ImmersionService $immersion): JsonResponse
    {
        $immersion->saveAsClient($this->client($request, 'portal.documents.upload'), $request->user(), $request->validate(ImmersionService::rules()));

        return $this->questionnaire($request, $immersion);
    }

    private function reportList(Request $request, Client $client, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->portal->reports($client), 'can' => ['upload' => $client->allow_uploads && $request->user()->hasPermission('portal.documents.upload', $client->workspace_id)]], $status);
    }

    public function download(Request $request, string $workspace, int $document, WorkspaceStorageService $storage): Response
    {
        return $storage->download($this->portal->report($this->client($request, 'portal.reports.view'), $document));
    }

    private function client(Request $request, string $permission): Client
    {
        return $this->portal->client($this->workspace(), $request->user(), $request->integer('client_id') ?: null, $permission);
    }
}
