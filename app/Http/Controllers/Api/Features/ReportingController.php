<?php

namespace App\Http\Controllers\Api\Features;

use App\Models\Client;
use App\Models\ClientSync;
use App\Services\Reporting\AgencyDashboardService;
use App\Services\Reporting\ContentReturnService;
use App\Services\Reporting\DomainSnapshotService;
use App\Services\Reporting\KeywordGapService;
use App\Services\Reporting\PerformanceService;
use App\Services\Reporting\SatisfactionService;
use App\Services\Reporting\SurveyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportingController extends FeatureController
{
    public function __construct(private PerformanceService $performance, private ContentReturnService $contentReturn, private SurveyService $surveys, private KeywordGapService $gap) {}

    public function agency(Request $request, AgencyDashboardService $agency): JsonResponse
    {
        return $this->data($agency->show($this->workspace(), $request->user()));
    }

    public function aiCosts(Request $request, AgencyDashboardService $agency): JsonResponse
    {
        return $this->data($agency->aiCosts($this->workspace(), $request->user()));
    }

    public function clients(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('reporting.performance.view', $this->workspace()), 403);

        return $this->data(Client::query()->visibleTo($request->user(), $this->workspace())->whereBelongsTo($this->workspace())->orderBy('name')->get(['id', 'name'])->map(fn ($client) => ['value' => $client->id, 'label' => $client->name]));
    }

    public function performance(Request $request, string $workspace, int $client): JsonResponse
    {
        abort_unless($request->user()->hasPermission('reporting.performance.view', $this->workspace()), 403);

        $client = $this->openClient($client);

        $update = $request->user()->hasPermission('reporting.performance.update', $this->workspace());

        return $this->data([...$this->performance->dashboard($client), 'client_id' => $client->id, 'content_return' => $this->contentReturn->for($client, $request->user()), 'can_update' => $update, 'gap_search' => $update ? $this->gap->offer($client) : null,
            'domains' => app(DomainSnapshotService::class)->forStaff($client),
            'sync_problem' => $update ? ClientSync::query()->whereBelongsTo($client)->where('source', 'semrush')->value('error') : null,
            'reviews' => $request->user()->hasPermission('reporting.surveys.view', $this->workspace()) ? $client->reviews()->latest('reviewed_on')->limit(100)->get()->map->only(['id', 'stars', 'text', 'reviewed_on', 'source']) : null]);
    }

    public function findGap(Request $request, string $workspace, int $client): JsonResponse
    {
        $this->gap->request($this->openClient($client), $request->user());

        return $this->data(['message' => 'The search has started. You get a notification when it is done.'], 202);
    }

    /** Everything the client ranks for, or with a topic, ideas around it. */
    public function readSemrush(Request $request, string $workspace, int $client): JsonResponse
    {
        $topic = $request->validate(['topic' => ['nullable', 'string', 'max:100']])['topic'] ?? null;
        $this->gap->read($this->openClient($client), $request->user(), $topic);

        return $this->data(['message' => 'Semrush is being read. You get a notification when it is done.'], 202);
    }

    public function follow(Request $request, string $workspace, int $client, int $keyword): JsonResponse
    {
        $this->performance->follow($this->openClient($client), $request->user(), $keyword, $request->validate(['follow' => ['required', 'boolean']])['follow']);

        return $this->performance($request, $workspace, $client);
    }

    public function import(Request $request, string $workspace, int $client): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:10240', 'extensions:csv,txt,xlsx'], 'date' => ['required', 'date', 'before_or_equal:tomorrow']]);

        return $this->data($this->performance->import($this->openClient($client), $request->user(), $request->file('file'), $data['date'], $request->boolean('semrush')));
    }

    /** Visits, clicks, impressions and enquiries by date, from an exported file. */
    public function importMetrics(Request $request, string $workspace, int $client): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240', 'extensions:csv,txt,xlsx']]);

        return $this->data($this->performance->importMetrics($this->openClient($client), $request->user(), $request->file('file')));
    }

    public function track(Request $request, string $workspace, int $client): JsonResponse
    {
        $this->performance->track($this->openClient($client), $request->user(), $request->validate(['keyword' => ['required', 'string', 'max:200'], 'volume' => ['nullable', 'integer', 'min:0', 'max:2000000000'], 'intent' => ['nullable', 'string', 'max:30'], 'is_brand' => ['boolean']]));

        return $this->performance($request, $workspace, $client);
    }

    public function untrack(Request $request, string $workspace, int $client, int $keyword): JsonResponse
    {
        $this->performance->untrack($this->openClient($client), $request->user(), $keyword);

        return $this->performance($request, $workspace, $client);
    }

    public function surveys(Request $request, SatisfactionService $satisfaction): JsonResponse
    {
        return response()->json(['data' => $this->surveys->overview($this->workspace(), $request->user()), 'weights' => $request->user()->hasPermission('reporting.satisfaction.update', $this->workspace()) ? $satisfaction->weights($this->workspace()) : null, 'labels' => SatisfactionService::LABELS]);
    }

    public function saveWeights(Request $request, SatisfactionService $satisfaction): JsonResponse
    {
        $rules = ['weights' => ['required', 'array']];
        foreach (array_keys(SatisfactionService::LABELS) as $key) {
            $rules["weights.$key"] = ['required', 'integer', 'between:0,100'];
        }
        $weights = $request->validate($rules)['weights'];
        abort_if(array_sum($weights) !== 100, 422, 'The weights must add up to 100.');

        return $this->data($satisfaction->saveWeights($this->workspace(), $request->user(), $weights));
    }

    public function sendSurvey(Request $request, string $workspace, int $client): JsonResponse
    {
        return $this->data(['status' => $this->surveys->send($this->openClient($client), $request->user())->status]);
    }

    public function requestReview(Request $request, string $workspace, int $client): JsonResponse
    {
        $this->surveys->requestReview($this->openClient($client), $request->user());

        return $this->data(null);
    }

    public function addReview(Request $request, string $workspace, int $client): JsonResponse
    {
        $this->surveys->addReview($this->openClient($client), $request->user(), $request->validate(['stars' => ['required', 'integer', 'between:1,5'], 'text' => ['nullable', 'string', 'max:5000'], 'reviewed_on' => ['required', 'date', 'before_or_equal:tomorrow']]));

        return $this->data(null);
    }
}
