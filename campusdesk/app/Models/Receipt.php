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
     * Reduce anything a staff member might type into the six character code.
     *
     * Accepts the printed label, a code with or without the prefix and year, any
     * case, and stray spaces or dashes. O/I/L are read as 0/1/1 because those
     * letters are not in the code alphabet.
     */
    public static function normalizeCode(string $input): ?string
    {
        $value = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $input) ?? '');
        $value = strtr($value, ['O' => '0', 'I' => '1', 'L' => '1']);

        if (preg_match('/^(?:CD)?\d{4}([0-9A-Z]{6})$/', $value, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/^[0-9A-Z]{6}$/', $value) === 1) {
            return $value;
        }

        return null;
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
