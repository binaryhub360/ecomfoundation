<?php

namespace App\Http\Controllers\Api\V2;

use App\Models\Order;
use Illuminate\Http\Request;


class OfflinePaymentController extends Controller
{
    public function submit(Request $request)
    {
        // Security (SEC-27): this endpoint was public and changed any order.
        // It now requires a token (see routes/api.php) and only accepts the
        // caller's own unpaid manual-payment orders.
        $order = Order::where('id', $request->order_id)
            ->where('user_id', auth()->user()->id)
            ->where('payment_status', '!=', 'paid')
            ->first();
        if ($order == null) {
            return response()->json(['result' => false, 'message' => translate('Order not found')], 404);
        }

        if($request->name != null && $request->amount != null && $request->trx_id != null){
            $data['name']   = $request->name;
            $data['amount'] = $request->amount;
            $data['trx_id'] = $request->trx_id;
            $data['photo']  = $request->photo;
        }
        else {
            return response()->json([
                'result' => false,
                'message' => translate('Something went wrong')
            ]);
        }

        $order->manual_payment_data = json_encode($data);
        $order->payment_type = $request->payment_option;
        $order->payment_status = 'Submitted';
        $order->manual_payment = 1;

        $order->save();
        return response()->json([
            'result' => true,
            'message' => translate('Submitted Successfully')
        ]);
    }
}
