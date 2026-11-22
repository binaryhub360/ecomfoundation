<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Resources\V2\WalletCollection;
use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\User;
use App\Models\Wallet;
use App\Utility\NotificationUtility;
use Illuminate\Http\Request;
use App\Exceptions\WalletPaymentAborted;
use Illuminate\Support\Facades\DB;

class WalletController extends Controller
{
    public function balance()
    {
        $user = User::find(auth()->user()->id);
        $latest = Wallet::where('user_id', auth()->user()->id)->latest()->first();
        return response()->json([
            'balance' => single_price($user->balance),
            'last_recharged' => $latest == null ? "Not Available" : $latest->created_at->diffForHumans(),
        ]);
    }

    public function walletRechargeHistory()
    {
        return new WalletCollection(Wallet::where('user_id', auth()->user()->id)->latest()->paginate(10));
    }

    /**
     * Security (SEC-13): the balance check and debit used user_id and amount
     * from the request while the order was built from the caller's cart and
     * marked paid, so amount=0 gave free orders, a negative amount credited
     * the wallet, and another user_id spent someone else's balance.
     *
     * Now: the payer is always the authenticated user, the amount is the
     * created order's grand total, and order creation + debit run in one
     * transaction with the wallet row locked.
     */
    public function processPayment(Request $request)
    {
        $userId = auth()->user()->id;

        // Build the order as "wallet_pending" so the order-placed notification
        // is not sent from inside a transaction that may still roll back.
        $request->merge(['payment_type' => 'wallet_pending']);

        try {
            [$response, $combined_order] = DB::transaction(function () use ($request, $userId) {
                $payer = User::whereKey($userId)->lockForUpdate()->firstOrFail();

                $response = (new OrderController)->store($request, true);
                $decoded = $response->original;
                if (empty($decoded['result'])) {
                    throw new WalletPaymentAborted($response);
                }

                $combined_order = CombinedOrder::findOrFail($decoded['combined_order_id']);
                $total = (float) $combined_order->grand_total;

                if ($total < 0 || (float) $payer->balance < $total) {
                    throw new WalletPaymentAborted(response()->json([
                        'result' => false,
                        'combined_order_id' => 0,
                        'message' => translate('Insufficient wallet balance')
                    ]));
                }

                $payer->balance = (float) $payer->balance - $total;
                $payer->save();

                Order::where('combined_order_id', $combined_order->id)->update(['payment_type' => 'wallet']);

                return [$response, $combined_order];
            });
        } catch (WalletPaymentAborted $aborted) {
            return $aborted->response;
        }

        foreach ($combined_order->orders()->get() as $order) {
            calculateCommissionAffilationClubPoint($order);
            NotificationUtility::sendOrderPlacedNotification($order);
        }

        return $response;
    }

    public function offline_recharge(Request $request)
    {
        $wallet = new Wallet;
        $wallet->user_id = auth()->user()->id;
        $wallet->amount = $request->amount;
        $wallet->payment_method = $request->payment_option;
        $wallet->payment_details = $request->trx_id;
        $wallet->approval = 0;
        $wallet->offline_payment = 1;
        $wallet->reciept = $request->photo;
        $wallet->save();
        return response()->json([
            'result' => true,
            'message' => translate('Offline Recharge has been done. Please wait for response.')
        ]);
    }

}
