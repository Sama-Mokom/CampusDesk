<?php

namespace App\Services;

use App\Http\Resources\ReceiptResource;
use App\Models\Request as DocumentRequest;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Builds the receipt once for every consumer — the JSON endpoint, the printable
 * PDF, and the email attachment — so the screen and the paper cannot disagree.
 */
class ReceiptDocument
{
    /** @return array<string, mixed> */
    public function data(DocumentRequest $request): array
    {
        $loaded = $request->load([
            'requestType',
            'student.studentProfile.programme',
            'student.studentProfile.department',
            'student.studentProfile.faculty',
            'payments',
            'statusHistories',
            'receipt',
            'pickupRecord',
        ]);

        return (new ReceiptResource($loaded))->resolve(request());
    }

    public function pdf(DocumentRequest $request, string $format = 'a5'): string
    {
        $format = strtolower($format);

        return Pdf::loadView('receipts.pickup', [
            'data'        => $this->data($request),
            'paper'       => strtoupper($format),
            'university'  => config('receipts.university_name'),
            'platform'    => config('receipts.platform_name'),
            'timezone'    => config('receipts.timezone'),
            'dateFormat'  => config('receipts.date_format'),
            'generatedAt' => now()->setTimezone(config('receipts.timezone')),
        ])
            // Without subsetting, dompdf embeds the whole DejaVu families and a
            // one-page receipt becomes ~1.1 MB. Mail sandboxes cap attachment
            // sizes, so the PDF silently never reaches the student.
            ->setOption('isFontSubsettingEnabled', true)
            ->setPaper($format, 'portrait')
            ->output();
    }
}
