<?php

namespace App\Services\Sales;

use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/** A lead that did not pass the checks. Reads like any validation error, and also names the existing lead. */
class LeadRefused extends ValidationException
{
    /** @var list<array{code: string, field: string, message: string, can_override: bool, lead?: array}> */
    public array $findings = [];

    /** @param list<array{code: string, field: string, message: string, can_override: bool, lead?: array}> $findings */
    public static function because(array $findings): self
    {
        $exception = self::withMessages(collect($findings)->groupBy('field')->map(fn ($rows) => $rows->pluck('message')->all())->all());
        $exception->findings = $findings;

        return $exception;
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'errors' => $this->errors(), 'checks' => $this->findings], 422);
    }
}
