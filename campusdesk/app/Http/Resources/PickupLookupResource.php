<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a staff member sees after typing a receipt code: everything needed to
 * check the student's identity against the document in their hand.
 *
 * @mixin \App\Models\Receipt
 */
class PickupLookupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $receipt = $this->resource;
        $document = $receipt->request;
        $student = $document->student;
        $profile = $student?->studentProfile;

        $payments = $document->payments
            ->where('status', 'successful')
            ->sortBy('id')
            ->values();

        $pickup = $document->pickupRecord;

        return [
            'state' => $document->status === 'collected' ? 'collected' : 'ready',
            'receipt' => [
                'code'      => $receipt->receiptCode(),
                'issued_at' => $receipt->issued_at?->toIso8601String(),
            ],
            'student' => [
                'name'       => $student?->name,
                'matricule'  => $profile?->matricule,
                'level'      => $profile?->level,
                'programme'  => $profile?->programme?->name,
                'department' => $profile?->department?->name,
                'faculty'    => $profile?->faculty?->name,
            ],
            'document' => [
                'request_id'   => $document->id,
                'type'         => $document->requestType?->name,
                'tier'         => $document->tier_name_snapshot,
                'submitted_at' => $document->created_at?->toIso8601String(),
                'ready_at'     => $document->statusHistories
                    ->where('new_status', 'ready')
                    ->sortByDesc('changed_at')
                    ->first()?->changed_at,
            ],
            'payments' => $payments->map(fn ($payment) => [
                'type'      => $payment->payment_type,
                'reference' => $payment->provider_transaction_id ?: $payment->external_id,
                'amount'    => (int) $payment->amount,
                'currency'  => $payment->currency,
                'paid_at'   => ($payment->completed_at ?? $payment->initiated_at)?->toIso8601String(),
            ])->all(),
            'total_paid' => (int) $payments->sum('amount'),
            'currency'   => $document->currency,
            'office'     => [
                'id'           => $document->pickup_department_id,
                'name'         => $document->pickup_office_name_snapshot,
                'instructions' => $document->requestType?->collection_instructions,
            ],
            'pickup' => $pickup === null ? null : [
                'collected_at'     => $pickup->collected_at?->toIso8601String(),
                'office_name'      => $pickup->office_name_snapshot,
                'handed_over_by'   => $pickup->handed_over_by_name,
                'received_by_note' => $pickup->received_by_note,
                'is_override'      => $pickup->is_override,
            ],
        ];
    }
}
