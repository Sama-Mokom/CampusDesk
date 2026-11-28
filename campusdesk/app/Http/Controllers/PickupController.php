<?php

namespace App\Http\Controllers;

use App\Http\Requests\PickupHandoverRequest;
use App\Http\Requests\PickupOverrideRequest;
use App\Http\Resources\AwaitingPickupResource;
use App\Http\Resources\PickupLookupResource;
use App\Http\Resources\PickupRecordResource;
use App\Http\Resources\RequestResource;
use App\Models\AdministrativeAction;
use App\Models\Department;
use App\Models\Notification;
use App\Models\Receipt;
use App\Models\Request as DocumentRequest;
use App\Models\StatusHistory;
use App\Services\PickupHandoverService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

    /**
     * POST /api/pickup/handovers/override
     */
    public function override(PickupOverrideRequest $request)
    {
        $record = $this->handovers->override(
            (int) $request->validated()['request_id'],
            $request->user(),
            $request->validated()['reason'],
            $request->validated()['received_by_note'] ?? null,
        );

        return response()->json([
            'message' => 'Document handed over without a receipt.',
            'pickup'  => new PickupRecordResource($record),
        ]);
    }

    /**
     * PATCH /api/admin/requests/{request}/pickup-office
     *
     * Re-point one request at a different collection office, because the
     * document physically moved. Logged, and only while awaiting collection.
     */
    public function repointOffice(Request $httpRequest, DocumentRequest $request)
    {
        $data = $httpRequest->validate([
            'pickup_department_id' => ['required', 'integer', 'exists:departments,id'],
            'reason'               => ['required', 'string', 'min:10', 'max:500'],
        ]);

        abort_if(
            $request->status === DocumentRequest::STATUS_COLLECTED,
            409,
            'A collected request cannot be re-pointed.',
        );

        $office = Department::findOrFail($data['pickup_department_id']);

        DB::transaction(function () use ($request, $office, $data, $httpRequest) {
            $before = [
                'pickup_department_id'        => $request->pickup_department_id,
                'pickup_office_name_snapshot' => $request->pickup_office_name_snapshot,
            ];

            $request->update([
                'pickup_department_id'        => $office->id,
                'pickup_office_name_snapshot' => $office->name,
            ]);

            AdministrativeAction::create([
                'actor_id'      => $httpRequest->user()->id,
                'action'        => 'request.pickup_office_repointed',
                'subject_type'  => DocumentRequest::class,
                'subject_id'    => $request->id,
                'before_values' => $before,
                'after_values'  => [
                    'pickup_department_id'        => $office->id,
                    'pickup_office_name_snapshot' => $office->name,
                ],
                'metadata'      => ['reason' => $data['reason']],
            ]);

            Notification::create([
                'user_id' => $request->student_id,
                'type'    => 'request_pickup_office_changed',
                'message' => "Your document will now be collected at {$office->name}. Download your receipt again for the updated office.",
            ]);
        });

        return response()->json([
            'message' => 'Collection office updated.',
            'data'    => new RequestResource(
                $request->fresh()->load(['requestType', 'receipt', 'pickupRecord'])
            ),
        ]);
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
