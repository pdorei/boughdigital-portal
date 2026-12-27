<?php

namespace App\Mcp\Tools\Reports;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\Prompt;
use App\Services\Ai\AiService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_prompts')]
#[Description('List the AI prompts of the portal with their current text. Super Admin only.')]
class ListPrompts extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::PromptsRead;
    }

    public function handle(Request $request, AiService $ai): ResponseFactory
    {
        $data = $request->validate(['key' => ['nullable', 'string', 'max:80']]);
        Gate::authorize('manage-platform-settings');
        // Upwork has no tools here, so its prompts are left out as well.
        $prompts = array_filter($ai->catalogue(), fn (Prompt $prompt) => ! str_starts_with($prompt->key, 'upwork.') && in_array($data['key'] ?? null, [null, $prompt->key], true));

        return Response::structured(['prompts' => array_values(array_map(fn (Prompt $prompt) => [
            ...$prompt->only(['key', 'name', 'description']), 'version' => $prompt->currentVersion->version, 'checked' => $prompt->currentVersion->verified_at !== null,
            'system' => $prompt->currentVersion->system, 'template' => $prompt->currentVersion->template,
        ], $prompts))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->description('Only this prompt.'),
        ];
    }
}
