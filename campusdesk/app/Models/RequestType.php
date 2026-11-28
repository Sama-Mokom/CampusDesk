<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RequestType extends Model
{
    /**
     * Request types are managed by trusted seed/admin workflows only. If a
     * public write endpoint is introduced, replace this with an allow-list.
     */
    protected $fillable = [
        'name',
        'description',
        'default_department_sequence',
        'pickup_department_id',
        'collection_instructions',
    ];

    public function requests(): HasMany
    {
        return $this->hasMany(Request::class);
    }

    /**
     * The office where documents of this type are handed over. Snapshotted onto
     * each request at submission, so changing it never moves in-flight requests.
     */
    public function pickupDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'pickup_department_id');
    }

    public function tiers(): HasMany
    {
        return $this->hasMany(RequestTypeTier::class);
    }

    public function activeTiers(): HasMany
    {
        return $this->hasMany(RequestTypeTier::class)->where('is_active', true)->orderBy('sort_order', 'asc')->orderBy('priority', 'asc');
    }

    protected function casts(): array
    {
        return [
            'default_department_sequence' => 'array',
        ];
    }
}
