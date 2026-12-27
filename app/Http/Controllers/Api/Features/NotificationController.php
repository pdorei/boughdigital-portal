<?php

namespace App\Http\Controllers\Api\Features;

use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends FeatureController
{
    public function index(Request $request): JsonResponse
    {
        $query = UserNotification::query()->whereBelongsTo($this->workspace())->where('user_id', $request->user()->id);

        return response()->json([
            'data' => (clone $query)->latest('id')->limit(30)->get()->map(fn (UserNotification $row) => ['id' => $row->id, 'text' => $row->text, 'path' => $row->path, 'read' => $row->read_at !== null, 'at' => $row->created_at?->toISOString()]),
            'unread' => $query->whereNull('read_at')->count(),
        ]);
    }

    public function read(Request $request): JsonResponse
    {
        $id = $request->validate(['id' => ['nullable', 'integer']])['id'] ?? null;
        UserNotification::query()->whereBelongsTo($this->workspace())->where('user_id', $request->user()->id)->whereNull('read_at')->when($id, fn ($q) => $q->whereKey($id))->update(['read_at' => now()]);

        return $this->index($request);
    }
}
