<?php

namespace App\Models;

use App\Enums\LeadStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Lead extends Model
{
    use BelongsToWorkspace;

    /** Figures Semrush can fill. semrush_fields names those it did. */
    public const SEARCH_FIGURES = ['organic_traffic', 'organic_keywords', 'keyword_gap'];

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function salesType(): BelongsTo
    {
        return $this->belongsTo(SalesType::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(LeadMessage::class);
    }

    public function proposal(): HasOne
    {
        return $this->hasOne(LeadProposal::class);
    }

    public function sends(): HasMany
    {
        return $this->hasMany(OutreachSend::class);
    }

    /** Written to in test mode only: nothing reached them, and they did not write to us. */
    public function onlySimulated(): bool
    {
        return $this->messages()->where('delivery', 'simulated')->exists() && $this->messages()->whereRaw("delivery is distinct from 'simulated'")->doesntExist();
    }

    protected function casts(): array
    {
        return [
            'status' => LeadStatus::class,
            'monthly_value' => 'decimal:2',
            'extra' => 'array',
            'semrush_fields' => 'array',
            'semrush_at' => 'datetime',
            'last_contact_at' => 'datetime',
            'won_at' => 'datetime',
            'meeting_at' => 'datetime',
            'follow_ups' => 'boolean',
            'email_problem_at' => 'datetime',
        ];
    }
}
