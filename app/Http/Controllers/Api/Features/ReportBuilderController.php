<?php

namespace App\Http\Controllers\Api\Features;

use App\Http\Resources\ClientDocumentResource;
use App\Services\Documents\ReportBuilderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportBuilderController extends FeatureController
{
    public function __construct(private ReportBuilderService $reports) {}

    public function options(Request $request, string $workspace, int $client): JsonResponse
    {
        return $this->data($this->reports->options($this->openClient($client), $request->user()));
    }

    /** Nothing is saved. */
    public function preview(Request $request, string $workspace, int $client): JsonResponse
    {
        return $this->data($this->reports->preview($this->openClient($client), $request->user(), $this->input($request)));
    }

    public function store(Request $request, string $workspace, int $client): JsonResponse
    {
        $found = $this->openClient($client);
        $data = $this->input($request);
        $more = $request->validate(['format' => ['required', Rule::in(['word', 'pdf'])], 'share' => ['sometimes', 'boolean']]);
        $document = $this->reports->save($found, $request->user(), $data, $more['format'], $more['share'] ?? false);

        return $this->data([...(new ClientDocumentResource($document->load('client')))->resolve($request), 'release_waiting' => ($more['share'] ?? false) && ! $document->visible_to_client], 201);
    }

    private function input(Request $request): array
    {
        return $request->validate([
            'type' => ['required', Rule::in(array_keys(ReportBuilderService::TYPES))], 'sections' => ['required', 'array', 'min:1'], 'sections.*' => [Rule::in(array_keys(ReportBuilderService::SECTIONS))],
            'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now()->subMonths(ReportBuilderService::MONTHS_BACK)->toDateString()], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:tomorrow'],
            'title' => ['nullable', 'string', 'max:200'], 'summary' => ['nullable', 'string', 'max:10000'], 'next' => ['nullable', 'string', 'max:10000'], 'crawl_id' => ['nullable', 'integer'],
        ]);
    }
}
