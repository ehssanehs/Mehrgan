<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Transaction;
use Illuminate\Support\Facades\Log;

/**
 * Side effects that belong to rejecting a payment, shared by the two admin
 * surfaces (Filament order actions and the Telegram receipt buttons).
 */
class OrderRejectionService
{
    /**
     * Undo the wallet credit of a rejected top-up.
     *
     * A wallet top-up has no subscription to disable, so approving it creates a
     * balance entry and rejecting it has to take that entry back. The reversal is
     * clamped to the current balance: if the customer already spent part of the
     * credit, the debt is logged instead of pushing the balance negative.
     *
     * Must be called while the order is still marked `paid` (before the caller
     * flips it to `rejected`).
     *
     * @return int The amount actually taken back from the balance.
     */
    public static function reverseWalletTopUp(Order $order): int
    {
        if ($order->plan_id || $order->status !== 'paid') {
            return 0;
        }

        $amount = (int) $order->amount;
        $user = $order->user;

        if ($amount <= 0 || ! $user) {
            return 0;
        }

        $reversed = min($amount, max(0, (int) $user->balance));

        if ($reversed > 0) {
            $user->decrement('balance', $reversed);

            Transaction::create([
                'user_id' => $user->id,
                'order_id' => $order->id,
                'amount' => $reversed,
                // The orders `transactions.type` enum spells this value `withdraw`
                // (see 2025_11_18 add_more_types_to_transactions_type_enum).
                'type' => 'withdraw',
                'status' => Transaction::STATUS_COMPLETED,
                'description' => 'برگشت شارژ کیف پول به دلیل رد فیش پرداخت',
                'metadata' => ['order_amount' => $amount, 'reversed_amount' => $reversed],
            ]);
        }

        if ($reversed < $amount) {
            Log::warning('Rejected wallet top-up could only be partially reversed.', [
                'order_id' => $order->id,
                'user_id' => $user->id,
                'credited' => $amount,
                'reversed' => $reversed,
                'remaining_unrecovered' => $amount - $reversed,
            ]);
        }

        return $reversed;
    }
}
