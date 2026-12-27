<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'issuer' => 'array',
            'currency' => Currency::class,
            'issue_date' => 'date',
            'due_date' => 'date',
            'paid_at' => 'date',
            'gst' => 'boolean',
            'subtotal' => 'decimal:2',
            'gst_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'rate_to_aud' => 'decimal:6',
            'rate_week' => 'date',
        ];
    }
}
