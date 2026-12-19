<?php

namespace App\Http\Requests\Admin\Database;

class RunMigrationsRequest extends DatabaseMaintenanceRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'confirm' => ['accepted'],
            'deployment_confirmed' => ['accepted'],
            // The pending list the Super Admin reviewed; the service re-checks it under the lock.
            'pending' => ['present', 'array'],
            'pending.*' => ['string', 'max:255'],
            // The status revision (hash of the reviewed files' contents); re-checked under the lock.
            'revision' => ['required', 'string', 'size:64'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirm.accepted' => 'Confirm that you want to run the pending migrations.',
            'deployment_confirmed.accepted' => 'Confirm that the deployment has finished uploading.',
            'revision.required' => 'Refresh the status and review the pending migrations again.',
        ];
    }
}
