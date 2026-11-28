<?php

namespace App\Console\Commands;

use App\Models\Request as DocumentRequest;
use App\Services\ReceiptIssuer;
use Illuminate\Console\Command;

class BackfillPickupReceipts extends Command
{
    protected $signature = 'receipts:backfill {--dry-run : Report what would be issued without writing anything}';

    protected $description = 'Issue pickup receipts for requests that are ready but have none yet';

    public function handle(ReceiptIssuer $issuer): int
    {
        // Requests collected before pickups existed are deliberately skipped: a
        // receipt minted after the fact would invent an authorisation that never
        // happened.
        $query = DocumentRequest::query()
            ->where('status', DocumentRequest::STATUS_READY)
            ->whereDoesntHave('receipt');

        $pending = (clone $query)->count();

        if ($this->option('dry-run')) {
            $this->info("Would issue {$pending} receipt(s) for ready requests.");

            return self::SUCCESS;
        }

        $issued = 0;

        $query->chunkById(100, function ($requests) use ($issuer, &$issued) {
            foreach ($requests as $request) {
                $issuer->issueFor($request);
                $issued++;
            }
        });

        $this->info("Issued {$issued} receipt(s) for ready requests.");

        return self::SUCCESS;
    }
}
