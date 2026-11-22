<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Ensures a gateway transaction reference (e.g. SSLCommerz val_id) is applied
 * at most once. Relies on the unique (gateway, reference) index of
 * payment_callback_receipts, so concurrent replays cannot both succeed.
 */
class PaymentCallbackGuard
{
    /**
     * @return bool true if this call claimed the reference, false if it had already been used
     */
    public function claim(string $gateway, string $reference, ?string $purpose = null, $userId = null, $amount = null): bool
    {
        if (trim($reference) === '') {
            return false;
        }

        $inserted = DB::table('payment_callback_receipts')->insertOrIgnore([
            'gateway' => $gateway,
            'reference' => $reference,
            'purpose' => $purpose,
            'user_id' => $userId,
            'amount' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $inserted === 1;
    }
}
