<?php

namespace App\Http\Controllers;

use App\Http\Requests\PickupHandoverRequest;
use App\Http\Resources\AwaitingPickupResource;
use App\Http\Resources\PickupLookupResource;
use App\Http\Resources\PickupRecordResource;
use App\Models\Receipt;
use App\Models\Request as DocumentRequest;
use App\Models\StatusHistory;
use App\Services\PickupHandoverService;
use Illuminate\Http\Request;

class PickupController extends Controller
{
    public function __construct(private readonly PickupHandoverService $handovers) {}

    /**
     * GET /api/pickup/receipts/{code}
     */
    public function lookup(Request $httpRequest, string $code)
    {
        $receipt = $this->receiptFor($code);

        abort_unless(
            $httpRequest->user()->staffDepartmentIds()->contains((int) $receipt->request->pickup_department_id),
            404,
            'No receipt found for your office.',
        );

        return new PickupLookupResource($this->loadForLookup($receipt));
    }

    /**
     * POST /api/pickup/handovers
     */
    public function handover(PickupHandoverRequest $request)
    {
        $receipt = $this->receiptFor($request->validated()['receipt_code']);

        $record = $this->handovers->handOver(
            $receipt,
            $request->user(),
            $request->validated()['received_by_note'] ?? null,
        );

        return response()->json([
            'message' => 'Document handed over.',
            'pickup'  => new PickupRecordResource($record),
        ]);
    }

    /**
     * GET /api/pickup/awaiting
     *
     * Read-only on purpose: releasing documents happens only through a receipt
     * lookup, so this list shows what is in the drawer without becoming a way to
     * bypass the receipt.
     */
    public function awaiting(Request $httpRequest)
    {
        $departmentIds = $httpRequest->user()->staffDepartmentIds();

        $rows = DocumentRequest::query()
            ->where('status', DocumentRequest::STATUS_READY)
            ->whereIn('pickup_department_id', $departmentIds)
            ->with(['requestType', 'student.studentProfile'])
            ->addSelect([
                'ready_at' => StatusHistory::query()
                    ->select('changed_at')
                    ->whereColumn('request_id', 'requests.id')
                    ->where('new_status', DocumentRequest::STATUS_READY)
                    ->orderByDesc('changed_at')
                    ->limit(1),
            ])
            ->get()
            ->sortBy(fn (DocumentRequest $row) => $row->ready_at ?? $row->updated_at)
            ->values();

        return AwaitingPickupResource::collection($rows);
    }

    private function receiptFor(string $code): Receipt
    {
        $normalized = Receipt::normalizeCode($code);

        abort_if($normalized === null, 404, 'No receipt found for your office.');

        $receipt = Receipt::where('code', $normalized)->first();

        abort_if($receipt === null, 404, 'No receipt found for your office.');

        return $receipt;
    }

    private function loadForLookup(Receipt $receipt): Receipt
    {
        return $receipt->load([
            'request.requestType',
            'request.student.studentProfile.programme',
            'request.student.studentProfile.department',
            'request.student.studentProfile.faculty',
            'request.payments',
            'request.statusHistories',
            'request.pickupRecord',
        ]);
    }
}
