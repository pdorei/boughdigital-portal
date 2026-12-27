<?php

namespace App\Http\Requests\Upwork;

use App\Enums\UpworkSampleFormat;
use App\Http\Requests\Documents\StoreDocumentRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * A work sample (Upwork > Profile). Sent as multipart form data because it
 * may carry a file; the same file types and size limit as client documents.
 */
class UpworkSampleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-upwork') ?? false;
    }

    protected function prepareForValidation(): void
    {
        // Multipart sends booleans and empty values as strings.
        if ($this->has('client_safe')) {
            $this->merge(['client_safe' => filter_var($this->input('client_safe'), FILTER_VALIDATE_BOOLEAN)]);
        }

        foreach (['url', 'result'] as $key) {
            if ($this->input($key) === '') {
                $this->merge([$key => null]);
            }
        }
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post') && $this->route('upworkSample') === null;
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:255'],
            'format' => [$required, Rule::enum(UpworkSampleFormat::class)],
            'tags' => ['sometimes', 'nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:60'],
            'url' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'result' => ['sometimes', 'nullable', 'string', 'max:300'],
            'client_safe' => ['sometimes', 'boolean'],
            'file' => ['sometimes', 'nullable', File::types(StoreDocumentRequest::ALLOWED_EXTENSIONS)->extensions(StoreDocumentRequest::ALLOWED_EXTENSIONS)->max(StoreDocumentRequest::MAX_UPLOAD_KILOBYTES)],
        ];
    }

    public function attributes(): array
    {
        return ['url' => 'link', 'result' => 'one-line result', 'client_safe' => 'client-safe'];
    }
}
