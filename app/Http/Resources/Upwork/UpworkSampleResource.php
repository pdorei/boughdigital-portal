<?php

namespace App\Http\Resources\Upwork;

use App\Models\UpworkSample;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A work sample. The stored file path is never returned: a file is only
 * reachable through download_url (authorized, Super Admin only).
 *
 * @mixin UpworkSample
 */
class UpworkSampleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'format' => $this->format->value,
            'format_label' => $this->format->label(),
            'tags' => $this->tags ?? [],
            'url' => $this->url,
            'has_file' => $this->hasFile(),
            'file_name' => $this->hasFile() ? $this->file_name : null,
            'file_size' => $this->hasFile() ? $this->file_size : null,
            'download_url' => $this->hasFile() ? route('admin.api.upwork.samples.download', $this->id, false) : null,
            'result' => $this->result,
            'client_safe' => $this->client_safe,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
