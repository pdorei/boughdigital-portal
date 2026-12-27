<?php

namespace App\Http\Requests\Clients;

use App\Enums\ClientStatus;
use App\Enums\DocumentFolder;
use App\Services\Clients\ClientService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClientRequest extends FormRequest
{
    public function rules(): array
    {
        return self::fieldRules(creating: $this->isMethod('POST'));
    }

    /**
     * Shared with the MCP client tools so every interface validates the same way.
     * Slug uniqueness is enforced by ClientService.
     */
    public static function fieldRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'website_url' => ['nullable', 'url', 'max:255'],
            'status' => [$creating ? 'nullable' : 'sometimes', Rule::enum(ClientStatus::class)],
            'metadata' => ['nullable', 'array'],
            'country' => ['sometimes', 'nullable', 'string', 'max:80'],
            'industry' => ['sometimes', 'nullable', 'string', 'max:120'],
            'sales_type_id' => ['sometimes', 'nullable', 'integer'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'ended_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'team_leader_id' => ['sometimes', 'nullable', 'integer'],
            'lead_writer_id' => ['sometimes', 'nullable', 'integer'],
            'delivery_method' => ['sometimes', 'nullable', Rule::in(ClientService::DELIVERY_METHODS)],
            'monthly_word_allowance' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'registration_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'address' => ['sometimes', 'nullable', 'string', 'max:300'],
            'mailing_address' => ['sometimes', 'nullable', 'string', 'max:300'],
            'allow_uploads' => ['sometimes', 'boolean'],
            'folders' => ['sometimes', 'nullable', 'array', 'list'],
            'folders.*' => [Rule::enum(DocumentFolder::class)],
            'show_writer_names' => ['sometimes', 'boolean'],
            'other_domains' => ['sometimes', 'nullable', 'array', 'list', 'max:20'],
            'other_domains.*' => ['string', 'max:255', 'regex:/^(https?:\/\/)?([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}\/?$/i'],
        ];
    }
}
