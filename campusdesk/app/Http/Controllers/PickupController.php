<?php

namespace App\Http\Controllers;

use App\Http\Resources\PickupLookupResource;
use App\Models\Receipt;
use Illuminate\Http\Request;

class PickupController extends Controller
{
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
