<?php

namespace App\Http\Controllers\Admin\Api;

use App\Enums\Currency;
use App\Http\Controllers\Controller;
use App\Models\Prompt;
use App\Services\Ai\AiService;
use App\Services\Integrations\IntegrationStatusService;
use App\Services\Money\FxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Super Admin tools for Portal 2027: prompts, exchange rates and service status. */
class OperationsController extends Controller
{
    public function __construct(private AiService $ai, private FxService $fx) {}

    public function prompts(): JsonResponse
    {
        return response()->json(['data' => array_map($this->prompt(...), $this->ai->catalogue()), 'models' => array_map(fn ($id, $model) => ['value' => $id, 'label' => $model['label']], array_keys(config('services.anthropic.models')), config('services.anthropic.models'))]);
    }

    public function savePrompt(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['system' => ['required', 'string', 'max:20000'], 'template' => ['required', 'string', 'max:20000'], 'model' => ['nullable', Rule::in(array_keys(config('services.anthropic.models')))]]);
        $this->ai->saveVersion($request->user(), $this->ai->find($key), $data);

        return response()->json(['data' => $this->prompt($this->ai->find($key))]);
    }

    public function verifyPrompt(Request $request, string $key): JsonResponse
    {
        $this->ai->verify($request->user(), $this->ai->find($key));

        return response()->json(['data' => $this->prompt($this->ai->find($key))]);
    }

    public function restorePrompt(Request $request, string $key, int $version): JsonResponse
    {
        $this->ai->restore($request->user(), $this->ai->find($key), $version);

        return response()->json(['data' => $this->prompt($this->ai->find($key))]);
    }

    public function rates(): JsonResponse
    {
        return response()->json(['data' => $this->fx->recent(), 'currencies' => array_values(array_filter(Currency::options(), fn ($option) => $option['value'] !== 'AUD'))]);
    }

    public function saveRate(Request $request): JsonResponse
    {
        $data = $request->validate(['currency' => ['required', Rule::enum(Currency::class)->except(Currency::Aud)], 'date' => ['required', 'date'], 'rate' => ['required', 'numeric', 'gt:0', 'max:10000']]);
        $this->fx->save($request->user(), $data['currency'], $data['date'], (float) $data['rate']);

        return $this->rates();
    }

    public function services(IntegrationStatusService $services): JsonResponse
    {
        return response()->json(['data' => $services->all()]);
    }

    private function prompt(Prompt $prompt): array
    {
        $version = $prompt->currentVersion;

        return [
            'key' => $prompt->key, 'name' => $prompt->name, 'description' => $prompt->description, 'version' => $version->version, 'system' => $version->system, 'template' => $version->template, 'model' => $version->model, 'model_used' => $this->ai->modelLabel($version, $prompt->key),
            'verified' => $version->verified_at !== null, 'updated_at' => $version->created_at?->toISOString(),
            'history' => $prompt->versions()->with('creator:id,name')->latest('version')->limit(20)->get()->map(fn ($row) => ['version' => $row->version, 'by' => $row->creator?->name ?? 'Default', 'at' => $row->created_at?->toISOString(), 'verified' => $row->verified_at !== null, 'system' => $row->system, 'template' => $row->template]),
        ];
    }
}
