<?php

namespace App\Http\Requests\Admin\Database;

use App\Services\Database\DatabaseMaintenanceService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Base for Admin › Database actions: Super Admin only (the manage-database gate).
 */
abstract class DatabaseMaintenanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-database') ?? false;
    }

    protected function maintenance(): DatabaseMaintenanceService
    {
        return app(DatabaseMaintenanceService::class);
    }
}
