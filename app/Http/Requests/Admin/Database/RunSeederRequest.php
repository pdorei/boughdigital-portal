<?php

namespace App\Http\Requests\Admin\Database;

use Illuminate\Validation\Rule;

class RunSeederRequest extends DatabaseMaintenanceRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Only seeder classes that live in database/seeders.
            'seeder' => ['required', 'string', Rule::in($this->maintenance()->seeders()->keys()->all())],
        ];
    }

    public function messages(): array
    {
        return [
            'seeder.in' => 'Only seeders in database/seeders can be run.',
        ];
    }
}
