<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Receipt extends Model
{
    use HasFactory;

    protected $fillable = [
        'request_id',
        'code',
        'issued_at',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class, 'request_id');
    }

    public function pickupRecord(): HasOne
    {
        return $this->hasOne(PickupRecord::class);
    }

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
        ];
    }

    /**
     * The human-facing receipt number: {prefix}-{issue year}-{code}.
     *
     * Only the six character code is stored. The prefix and year are derived so
     * that one fact lives in one column, and the year is rendered in local
     * university time so it never contradicts the printed date.
     */
    public function receiptCode(): string
    {
        $issuedAt = $this->issued_at ?? now();
        $year = $issuedAt->copy()->setTimezone(config('receipts.timezone'))->year;

        return sprintf(
            '%s-%d-%s',
            config('receipts.code_prefix'),
            $year,
            $this->code,
        );
    }
}
