<?php

namespace App\Services;

use App\Models\Receipt;
use App\Models\Request as DocumentRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

class ReceiptIssuer
{
    /**
     * Issue the one receipt a request is allowed to have.
     *
     * Called from the `ready` transition, so it runs inside the caller's
     * transaction. Idempotent: a request that already has a receipt gets the
     * existing row back instead of a second code.
     */
    public function issueFor(DocumentRequest $request): Receipt
    {
        $existing = Receipt::where('request_id', $request->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $attempts = max(1, (int) config('receipts.code_max_attempts', 5));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return Receipt::create([
                    'request_id' => $request->id,
                    'code'       => $this->randomCode(),
                    'issued_at'  => now(),
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                // Either a concurrent request issued the receipt first, or the
                // generated code collided with an existing one. Both are resolved
                // by looking again and, failing that, trying a new code.
                $existing = Receipt::where('request_id', $request->id)->first();

                if ($existing !== null) {
                    return $existing;
                }
            }
        }

        throw new RuntimeException('Unable to generate a unique receipt code after '.$attempts.' attempts.');
    }

    private function randomCode(): string
    {
        $alphabet = (string) config('receipts.code_alphabet');
        $length = max(1, (int) config('receipts.code_length', 6));
        $max = strlen($alphabet) - 1;

        $code = '';

        for ($position = 0; $position < $length; $position++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return $code;
    }
}
