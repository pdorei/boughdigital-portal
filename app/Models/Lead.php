<?php

namespace App\Models;

use App\Enums\EmailSource;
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

    /** Said where the new address came from, in this save. */
    private bool $sourceGiven = false;

    protected static function booted(): void
    {
        // Whatever path writes an address: without an origin it is "unknown", and outreach waits for a person.
        static::saving(function (Lead $lead): void {
            $address = fn (?string $email) => mb_strtolower(trim((string) $email));
            if ($address($lead->email) === '') {
                $lead->forceFill(['email_source' => null, 'email_source_note' => null, 'email_source_at' => null, 'email_source_by' => null]);
            } elseif (! $lead->sourceGiven && ($lead->exists ? $address($lead->email) !== $address($lead->getOriginal('email')) : $lead->email_source === null)) {
                $lead->forceFill(['email_source' => EmailSource::Unknown, 'email_source_note' => null, 'email_source_at' => null, 'email_source_by' => null]);
            }
            $lead->sourceGiven = false;
        });
    }

    /** The only way to say where the address of a lead came from. */
    public function sourceOfEmail(EmailSource $source, ?string $note, ?int $userId): static
    {
        $this->sourceGiven = true;

        return $this->forceFill(['email_source' => $source, 'email_source_note' => filled($note) ? mb_substr(trim($note), 0, 200) : null, 'email_source_at' => now(), 'email_source_by' => $userId]);
    }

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

    public function emailSourceUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'email_source_by');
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
            'email_source' => EmailSource::class,
            'email_source_at' => 'datetime',
            'monthly_value' => 'decimal:2',
            'extra' => 'array',
            'check_override' => 'array',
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
