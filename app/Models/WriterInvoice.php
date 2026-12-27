<?php

namespace App\Models;

use App\Enums\WriterInvoiceStatus;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\RecordsOrigin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WriterInvoice extends Model
{
    use BelongsToWorkspace, RecordsOrigin;

    protected $guarded = ['id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(WriterInvoiceEvent::class);
    }

    protected function casts(): array
    {
        return [
            'status' => WriterInvoiceStatus::class,
            'month' => 'date',
            'calculated_amount' => 'decimal:2',
            'uploaded_amount' => 'decimal:2',
            'breakdown' => 'array',
        ];
    }
}
