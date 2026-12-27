<?php

namespace App\Http\Controllers\Api\Features;

use App\Http\Controllers\Concerns\ResolvesWorkspaceClient;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/** Portal 2027 endpoints: validate, call the service (which authorizes) and return plain data. */
abstract class FeatureController extends Controller
{
    use ResolvesWorkspaceClient;

    protected function workspace(): Workspace
    {
        return app(TenantContext::class)->workspace();
    }

    protected function data(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /** The same shape as Laravel resource collections, which the shared list hook reads. */
    protected function page(LengthAwarePaginator $page, callable $present, array $extra = []): JsonResponse
    {
        return response()->json(['data' => array_map($present, $page->items()), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
        ], ...$extra]);
    }

    /** A client this person may open; anything else is not found. */
    protected function openClient(int $id): Client
    {
        $client = $this->workspaceClient($id);
        $this->authorize('view', $client);

        return $client;
    }
}
