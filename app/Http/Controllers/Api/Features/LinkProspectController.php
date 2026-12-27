<?php

namespace App\Http\Controllers\Api\Features;

use App\Models\LinkProspect;
use App\Models\LinkRecord;
use App\Services\Links\LinkProspectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LinkProspectController extends FeatureController
{
    public function __construct(private LinkProspectService $prospects) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $this->prospects->search($this->workspace(), $user, $request->validate(LinkProspectService::filterRules()));

        return $this->page($page, fn (LinkProspect $row) => $this->prospects->row($row, $user, $this->workspace()));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->data(['id' => $this->prospects->save($this->workspace(), $request->user(), $request->validate(LinkProspectService::prospectRules()))->id], 201);
    }

    public function update(Request $request, string $workspace, int $prospect): JsonResponse
    {
        $found = $this->prospects->find($this->workspace(), $prospect);

        return $this->data(['id' => $this->prospects->save($this->workspace(), $request->user(), $request->validate(LinkProspectService::prospectRules()), $found)->id]);
    }

    public function destroy(Request $request, string $workspace, int $prospect): JsonResponse
    {
        $this->prospects->delete($this->workspace(), $request->user(), $this->prospects->find($this->workspace(), $prospect));

        return $this->data(null);
    }

    public function storeLink(Request $request, string $workspace, int $prospect): JsonResponse
    {
        $found = $this->prospects->find($this->workspace(), $prospect);
        $data = $request->validate(LinkProspectService::linkRules());

        return $this->data($this->prospects->link($this->prospects->addLink($found, $this->openClient((int) $data['client_id']), $request->user(), $data)), 201);
    }

    public function destroyLink(Request $request, string $workspace, int $prospect, int $link): JsonResponse
    {
        $found = LinkRecord::query()->whereBelongsTo($this->workspace())->where('link_prospect_id', $prospect)->findOrFail($link);
        $this->prospects->removeLink($this->workspace(), $request->user(), $found);

        return $this->data(null);
    }
}
