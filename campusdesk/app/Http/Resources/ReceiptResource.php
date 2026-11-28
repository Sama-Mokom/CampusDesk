<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * Shapes the single source of receipt truth used by both the JSON endpoint and
 * the PDF template, so the paper and the screen can never disagree.
 *
 * @mixin \App\Models\Request
 */
class ReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $document = $this->resource;
        $receipt = $document->receipt;
        $profile = $document->student?->studentProfile;
        $payments = $document->payments
            ->where('status', 'successful')
            ->sortBy('id')
            ->values();

        // StatusHistory does not cast changed_at, so parse whatever the row holds.
        $readyAtRaw = $document->relationLoaded('statusHistories')
            ? $document->statusHistories->where('new_status', 'ready')->sortByDesc('changed_at')->first()?->changed_at
            : null;
        $readyAt = $readyAtRaw === null ? null : Carbon::parse($readyAtRaw);

        return [
            'receipt' => [
                'code'         => $receipt->receiptCode(),
                'issued_at'    => $receipt->issued_at?->toIso8601String(),
                'download_url' => url("/api/requests/{$document->id}/receipt.pdf"),
            ],
            'student' => [
                'name'       => $document->student?->name,
                'matricule'  => $profile?->matricule,
                'level'      => $profile?->level,
                'programme'  => $profile?->programme?->name,
                'department' => $profile?->department?->name,
                'faculty'    => $profile?->faculty?->name,
            ],
            'document' => [
                'type'         => $document->requestType?->name,
                'tier'         => $document->tier_name_snapshot,
                'description'  => $document->requestType?->description,
                'submitted_at' => $document->created_at?->toIso8601String(),
                'ready_at'     => $readyAt?->toIso8601String(),
            ],
            'payments' => $payments->map(fn ($payment) => [
                'type'      => $payment->payment_type,
                'reference' => $payment->provider_transaction_id ?: $payment->external_id,
                'provider'  => $payment->provider,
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
        ];
    }
}
