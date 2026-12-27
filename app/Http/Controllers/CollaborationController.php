<?php

namespace App\Http\Controllers;

use App\Services\Delivery\CollaborationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;

/** Called by the collaboration server only. The service decides for the person on each ticket. */
class CollaborationController extends Controller implements HasMiddleware
{
    public function __construct(private CollaborationService $collaboration) {}

    public static function middleware(): array
    {
        return [function (Request $request, \Closure $next) {
            abort_unless(CollaborationService::enabled() && hash_equals((string) config('portal.collaboration.secret'), (string) $request->bearerToken()), 404);

            return $next($request);
        }];
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate(['ticket' => ['required', 'string'], 'document' => ['required', 'string']]);

        return response()->json($this->collaboration->open($data['ticket'], $data['document']));
    }

    public function seed(Request $request): JsonResponse
    {
        $data = $request->validate(['ticket' => ['required', 'string'], 'state' => ['required', 'string'], 'revision' => ['required', 'integer']]);

        return response()->json(['state' => $this->collaboration->seed($data['ticket'], $data['state'], $data['revision'])]);
    }

    public function check(Request $request): JsonResponse
    {
        $data = $request->validate(['tickets' => ['required', 'array', 'max:100'], 'tickets.*' => ['string'], 'revision' => ['required', 'integer']]);

        return response()->json($this->collaboration->check($data['tickets'], $data['revision']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['tickets' => ['required', 'array', 'max:100'], 'tickets.*' => ['string'], 'title' => ['required', 'string', 'max:255'], 'body' => ['present', 'nullable', 'string', 'max:500000'], 'revision' => ['required', 'integer'], 'state' => ['required', 'string']]);

        return response()->json($this->collaboration->store($data['tickets'], $data['title'], (string) $data['body'], $data['revision'], $data['state']));
    }
}
