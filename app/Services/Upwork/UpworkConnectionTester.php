<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Models\User;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use App\Services\Upwork\Client\UpworkScopeException;

/**
 * "Test connection" on Admin > Connections: one small read-only GraphQL call
 * (the connected user's id and name), counted towards the daily API budget
 * as "connection_test". Refreshes the token first if it is due,
 * so a test also proves the refresh works. The result says exactly what
 * failed; only a real authentication failure marks Upwork as needing
 * reconnection.
 */
class UpworkConnectionTester
{
    public function __construct(
        private PlatformIntegrationService $integrations,
        private UpworkOAuthService $oauth,
        private GraphqlUpworkClient $client,
    ) {}

    /**
     * Every test that reached Upwork, passed or not, is kept in the history of the connection.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(User $user): array
    {
        if ($problem = UpworkDriver::problem()) {
            return ['ok' => false, 'message' => $problem];
        }

        if ($this->oauth->usesFixtures()) {
            return ['ok' => false, 'message' => 'Fixture mode (UPWORK_DRIVER=fake or unset): the portal uses test data and made no Upwork API call. Set UPWORK_DRIVER=graphql to test the real connection.'];
        }

        if (! $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected()) {
            return ['ok' => false, 'message' => 'Upwork is not connected. Connect it first.'];
        }

        $result = $this->ask();
        $this->integrations->logTest(PlatformIntegrationProvider::Upwork, $user, $result['ok'], $result['message']);

        return $result;
    }

    /** @return array{ok: bool, message: string} */
    private function ask(): array
    {
        try {
            $account = $this->client->currentUser();
        } catch (UpworkAuthenticationException $exception) {
            // accessToken() already marks a refused refresh; mark a rejected token too.
            $this->integrations->markError(PlatformIntegrationProvider::Upwork, $exception->getMessage());

            return ['ok' => false, 'message' => $exception->getMessage()];
        } catch (UpworkScopeException $exception) {
            $this->integrations->recordProblem(PlatformIntegrationProvider::Upwork, $exception->getMessage());

            return ['ok' => false, 'message' => $exception->getMessage()];
        } catch (UpworkRateLimitedException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage().' Try again in a few minutes.'];
        } catch (UpworkApiException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        $warnings = $this->client->pullWarnings();

        if ($warnings !== []) {
            $message = implode(' ', array_column($warnings, 'message'));
            $this->integrations->recordProblem(PlatformIntegrationProvider::Upwork, $message);

            return ['ok' => false, 'message' => 'Connected, but Upwork returned errors: '.$message];
        }

        if (blank($account['id'])) {
            return ['ok' => false, 'message' => 'Upwork answered without the user\'s id. The connection may lack the scope for the current user.'];
        }

        $this->integrations->recordSuccessfulTest(PlatformIntegrationProvider::Upwork, $account['name']);

        return ['ok' => true, 'message' => 'Upwork connection works'.(filled($account['name']) ? " (signed in as {$account['name']})." : '.')];
    }
}
