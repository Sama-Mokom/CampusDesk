<?php

namespace App\Observers;

use App\Models\Request as DocumentRequest;
use App\Services\ReceiptIssuer;

class RequestReceiptObserver
{
    public function __construct(private readonly ReceiptIssuer $receipts) {}

    /**
     * Mint the pickup receipt the moment a request becomes collectable.
     *
     * An observer rather than a call in the stage controller, so every path to
     * `ready` — final approval, seeders, the backfill command, and anything
     * added later — is covered by one choke point.
     */
    public function updated(DocumentRequest $request): void
    {
        if (! $request->wasChanged('status')) {
            return;
        }

        if ($request->status !== DocumentRequest::STATUS_READY) {
            return;
        }

        $this->receipts->issueFor($request);
    }
}
