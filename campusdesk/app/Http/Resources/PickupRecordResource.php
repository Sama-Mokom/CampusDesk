<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\PickupRecord */
class PickupRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'request_id'       => $this->request_id,
            'collected_at'     => $this->collected_at?->toIso8601String(),
            'office_name'      => $this->office_name_snapshot,
            'handed_over_by'   => $this->handed_over_by_name,
            'received_by_note' => $this->received_by_note,
            'is_override'      => (bool) $this->is_override,
        ];
    }
}
