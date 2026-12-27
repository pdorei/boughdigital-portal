<?php

namespace App\Models;

use App\Enums\BillingModel;
use App\Enums\Currency;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientCommercial extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * The agreed price for a type of content, or else the general one.
     *
     * @return array{piece: ?float, word: ?float}
     */
    public function priceFor(?string $type): array
    {
        $own = $type === null ? null : ($this->type_prices[$type] ?? null);
        $number = fn ($value) => $value === null ? null : (float) $value;

        return ['piece' => $number($own ? $own['piece_price'] ?? null : $this->piece_price), 'word' => $number($own ? $own['word_price'] ?? null : $this->word_price)];
    }

    protected function casts(): array
    {
        return [
            'billing_model' => BillingModel::class,
            'currency' => Currency::class,
            'retainer_fee' => 'decimal:2',
            'piece_price' => 'decimal:2',
            'word_price' => 'decimal:4',
            'margin_percent' => 'decimal:2',
            'enquiry_value' => 'decimal:2',
            'type_prices' => 'array',
        ];
    }
}
