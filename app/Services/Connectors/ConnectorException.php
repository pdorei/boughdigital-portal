<?php

namespace App\Services\Connectors;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An outside service refused or could not be reached. The message is written for the person using the portal and holds no key, token or address. */
class ConnectorException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'errors' => ['service' => [$this->getMessage()]]], 422);
    }
}
