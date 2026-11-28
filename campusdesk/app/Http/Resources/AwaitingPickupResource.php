<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * One row of the collection office's "awaiting pickup" list.
 *
 * Deliberately carries no receipt code: the list must never become a way to
 * release a document without the student's receipt.
 *
 * @mixin \App\Models\Request
 */
class AwaitingPickupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $readyAt = $this->ready_at ? Carbon::parse($this->ready_at) : null;
        $ageDays = $readyAt === null
            ? 0
            : (int) $readyAt->copy()->startOfDay()->diffInDays(now()->startOfDay(), false);

        return [
            'request_id'    => $this->id,
            'document_type' => $this->requestType?->name,
            'tier'          => $this->tier_name_snapshot,
            'student_name'  => $this->student?->name,
            'matricule'     => $this->student?->studentProfile?->matricule,
            'ready_at'      => $readyAt?->toIso8601String(),
            'age_days'      => max(0, $ageDays),
            'aged'          => $ageDays >= 30,
        ];
    }
}
