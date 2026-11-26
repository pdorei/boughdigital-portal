<?php

namespace App\Http\Requests\Admin\Database;

use Illuminate\Validation\Rule;

class RollbackMigrationRequest extends DatabaseMaintenanceRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Only exact names of migrations that have run: no paths, no unknown files.
            'migration' => ['required', 'string', Rule::in($this->maintenance()->migrations()->where('ran', true)->pluck('name')->all())],
            'confirmation' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'migration.in' => 'Only migrations that have run can be rolled back.',
        ];
    }
}
