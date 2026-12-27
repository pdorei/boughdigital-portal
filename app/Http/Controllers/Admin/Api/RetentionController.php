<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\RetentionRun;
use App\Services\Retention\ProviderDataSweep;
use App\Services\Retention\ProviderRetention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** How long data of Upwork and Semrush is kept, what would go now, and what was removed. Super Admins only. */
class RetentionController extends Controller
{
    public function __construct(private ProviderRetention $retention, private ProviderDataSweep $sweep) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'services' => array_map(fn (string $key, string $label) => [
                'key' => $key, 'label' => $label, ...ProviderRetention::settings($key), 'limit' => ProviderRetention::limit($key), 'limit_with_consent' => $key === ProviderRetention::SEMRUSH ? ProviderRetention::limit($key, true) : null,
                'blocked' => ProviderRetention::blocked($key), 'stock' => $this->sweep->stock($key),
            ], array_keys(ProviderRetention::PROVIDERS), ProviderRetention::PROVIDERS),
            'history' => RetentionRun::query()->with('user:id,name')->latest('id')->limit(50)->get()->map($this->run(...)),
        ]]);
    }

    public function update(Request $request, string $provider): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in([ProviderRetention::PREVIEW, ProviderRetention::DELETE])], 'period' => ['required', 'integer', 'min:1', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:300'], 'ai' => ['boolean'],
        ]);
        // Upwork is counted in hours, Semrush in days.
        $this->retention->save($request->user(), $provider, [...$data, 'hours' => $data['period'] * ($provider === ProviderRetention::SEMRUSH ? 24 : 1)]);

        return $this->show();
    }

    public function preview(Request $request, string $provider): JsonResponse
    {
        return response()->json(['data' => [...$this->run($this->sweep->preview($provider, $request->user())), 'stock' => $this->sweep->stock($provider)]]);
    }

    public function remove(Request $request, string $provider): JsonResponse
    {
        return response()->json(['data' => $this->run($this->sweep->remove($provider, $request->user()))]);
    }

    private function run(RetentionRun $run): array
    {
        return [...$run->only(['id', 'mode', 'hours', 'counts', 'total', 'error']), 'service' => ProviderRetention::PROVIDERS[$run->provider], 'by' => $run->user?->name, 'at' => $run->created_at?->toISOString()];
    }
}
