<?php

namespace App\Http\Requests\Admin\Database;

class RollbackBatchRequest extends DatabaseMaintenanceRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string', 'max:255'],
        ];
    }
}
