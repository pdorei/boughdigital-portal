<?php

namespace Tests\Concerns;

use App\Enums\McpScope;
use App\Services\Platform\McpTokenService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Testing\TestResponse;

/** Issues a token as someone of the fixtures and uses it at the real endpoint. */
trait CallsMcpTools
{
    /** @param  list<McpScope>  $scopes */
    protected function token(string $role, array $scopes, int $days = 30): string
    {
        $user = $this->people[$role]->fresh();

        return $this->inBrowser($role)->asWorkspace(fn () => app(McpTokenService::class)->issue($this->space, $user, "Claude of $role", array_map(fn (McpScope $scope) => $scope->value, $scopes), $days));
    }

    /** Back to the browser of someone, after a call with a token. */
    protected function inBrowser(string $role): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this->flushHeaders()->as($role);
    }

    private function asWorkspace(\Closure $work): mixed
    {
        return app(DatabaseContext::class)->with(['user', auth()->id(), $this->space->id], $work);
    }

    protected function useTool(string $token, string $name, array $arguments = [], string $slug = 'bough'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($token)->postJson("/mcp/$slug", ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
    }

    /** The answer of a tool that worked. */
    protected function answer(string $token, string $name, array $arguments = []): array
    {
        $response = $this->useTool($token, $name, $arguments)->assertOk();
        $this->assertFalse($response->json('result.isError') ?? true, $name.': '.$response->content());

        return $response->json('result.structuredContent');
    }

    protected function assertRefused(string $token, string $name, array $arguments = []): void
    {
        $response = $this->useTool($token, $name, $arguments);
        $this->assertTrue($response->json('error') !== null || $response->json('result.isError') === true, $name.': '.$response->content());
    }
}
