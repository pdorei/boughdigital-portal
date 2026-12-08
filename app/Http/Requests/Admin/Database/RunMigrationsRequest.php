<?php

namespace App\Http\Requests\Admin\Database;

use Illuminate\Foundation\Http\FormRequest;

class RunMigrationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-database') ?? false;
    }

    public function rules(): array
    {
        return [
            'deployment_confirmed' => ['accepted'],
            'revision' => ['required', 'string', 'size:64'],
        ];
    }
}
