<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PickupRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'request_id',
        'receipt_id',
        'office_department_id',
        'office_name_snapshot',
        'handed_over_by',
        'handed_over_by_name',
        'collected_at',
        'received_by_note',
        'is_override',
        'override_reason',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class, 'request_id');
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    public function officeDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'office_department_id');
    }

    public function handedOverBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_over_by');
    }

    protected function casts(): array
    {
        return [
            'collected_at' => 'datetime',
            'is_override' => 'boolean',
        ];
    }
}
