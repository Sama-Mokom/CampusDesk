<?php

namespace App\Services;

use App\Models\PickupRecord;
use App\Models\Receipt;
use App\Models\Request as DocumentRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PickupHandoverService
{
    public function __construct(
        private readonly RequestEventRecorder $events,
        private readonly RequestStatusNotificationService $notifications,
    ) {}

    /**
     * Release a document against the receipt the student presented.
     */
    public function handOver(Receipt $receipt, User $actor, ?string $receivedByNote = null): PickupRecord
    {
        return DB::transaction(function () use ($receipt, $actor, $receivedByNote) {
            $request = $this->lockRequest($receipt->request_id);

            abort_unless($this->mayRelease($request, $actor), 404, 'No receipt found for your office.');

            return $this->release($request, $receipt, $actor, $receivedByNote);
        });
    }

    private function lockRequest(int $requestId): DocumentRequest
    {
        return DocumentRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
    }

    private function release(
        DocumentRequest $request,
        ?Receipt $receipt,
        User $actor,
        ?string $receivedByNote,
        ?string $overrideReason = null,
    ): PickupRecord {
        abort_if(
            $request->pickupRecord()->exists(),
            409,
            'This document has already been handed over.',
        );

        abort_unless(
            $request->status === DocumentRequest::STATUS_READY,
            409,
            'This request is not ready for collection.',
        );

        $isOverride = $overrideReason !== null;

        $record = $request->pickupRecord()->create([
            'receipt_id'           => $receipt?->id,
            'office_department_id' => $request->pickup_department_id,
            'office_name_snapshot' => $request->pickup_office_name_snapshot ?? 'Collection office',
            'handed_over_by'       => $actor->id,
            'handed_over_by_name'  => $actor->name,
            'collected_at'         => now(),
            'received_by_note'     => $receivedByNote,
            'is_override'          => $isOverride,
            'override_reason'      => $overrideReason,
        ]);

        $request->update(['status' => DocumentRequest::STATUS_COLLECTED]);

        $request->statusHistories()->create([
            'old_status'       => DocumentRequest::STATUS_READY,
            'new_status'       => DocumentRequest::STATUS_COLLECTED,
            'changed_by'       => $actor->id,
            'request_stage_id' => null,
            'note'             => $isOverride
                ? 'Document handed over without a receipt. Reason: '.$overrideReason
                : 'Document handed over at the collection office.',
        ]);

        $this->events->recordRequestStatusChanged($request);
        $this->notifications->notifyStudent($request, DocumentRequest::STATUS_COLLECTED);

        return $record;
    }

    private function mayRelease(DocumentRequest $request, User $actor): bool
    {
        if ($actor->role !== 'staff' || $request->pickup_department_id === null) {
            return false;
        }

        return $actor->staffDepartmentIds()->contains((int) $request->pickup_department_id);
    }
}
