<?php

namespace App\Http\Controllers;

use App\Models\Request as DocumentRequest;
use App\Services\ReceiptDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ReceiptController extends Controller
{
    public function __construct(private readonly ReceiptDocument $documents) {}

    /**
     * GET /api/requests/{request}/receipt
     */
    public function show(Request $httpRequest, DocumentRequest $request)
    {
        $this->authorizeViewer($request);

        abort_if($request->receipt === null, 404, 'This request has no receipt.');

        return response()->json(['data' => $this->documents->data($request)]);
    }

    /**
     * GET /api/requests/{request}/receipt.pdf
     */
    public function pdf(Request $httpRequest, DocumentRequest $request)
    {
        $this->authorizeViewer($request);

        abort_if($request->receipt === null, 404, 'This request has no receipt.');

        $format = strtolower((string) $httpRequest->query('format', config('receipts.default_format', 'a5')));
        $allowed = config('receipts.formats', ['a5']);

        abort_unless(in_array($format, $allowed, true), 422, 'Unsupported receipt format.');

        return response($this->documents->pdf($request, $format), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => sprintf(
                'inline; filename="receipt-%s.pdf"',
                $request->receipt->code,
            ),
        ]);
    }

    /**
     * The owning student, or a Super Admin acting in a support capacity.
     */
    private function authorizeViewer(DocumentRequest $request): void
    {
        $user = Auth::user();

        $isOwner = $user !== null && (int) $request->student_id === (int) $user->id;
        $isSuperAdmin = $user !== null
            && $user->role === 'staff'
            && $user->staffProfile?->admin_level === 'super_admin';

        abort_unless($isOwner || $isSuperAdmin, 403);
    }
}
