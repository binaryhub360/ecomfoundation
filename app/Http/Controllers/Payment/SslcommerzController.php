<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CombinedOrder;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\WalletController;
use App\Models\CustomerPackage;
use App\Models\SellerPackage;
use App\Http\Controllers\CustomerPackageController;
use App\Http\Controllers\SellerPackageController;
use App\Http\Controllers\SSLCommerz;
use App\Models\Order;
use App\Models\User;
use App\Services\PaymentCallbackGuard;
use Session;
use Auth;

session_start();

class SslcommerzController extends Controller
{
   public function pay(Request $request)
    {
        # Here you have to receive all the order data to initate the payment.
        # Lets your oder trnsaction informations are saving in a table called "orders"
        # In orders table order uniq identity is "order_id","order_status" field contain status of the transaction, "grand_total" is the order amount to be paid and "currency" is for storing Site Currency which will be checked with paid currency.
        if (Session::has('payment_type')) {
            $userID = Auth::user()->id;
            $paymentType = Session::get('payment_type');
            $paymentData = $request->session()->get('payment_data');
            $post_data = array();
            $post_data['currency'] = "BDT";
            $post_data['tran_id'] = substr(md5($userID), 0, 10); // tran_id must be unique
            $post_data['value_a'] = $post_data['tran_id'];
            if ($paymentType == 'cart_payment') {
                $combined_order = CombinedOrder::findOrFail($request->session()->get('combined_order_id'));
                $post_data['total_amount'] = $combined_order->grand_total; # You cant not pay less than 10
                $post_data['tran_id'] = substr(md5($request->session()->get('combined_order_id')), 0, 10); // tran_id must be unique
                $post_data['value_a'] = $post_data['tran_id'];
                $post_data['value_b'] = $request->session()->get('combined_order_id');
            } elseif ($paymentType == 'order_re_payment') {
                $order = Order::findOrFail($paymentData['order_id']);
                $post_data['total_amount'] = $order->grand_total; # You cant not pay less than 10
                $post_data['value_b'] = $paymentData['order_id'];
            } elseif ($paymentType == 'wallet_payment') {
                $post_data['total_amount'] = $paymentData['amount']; # You cant not pay less than 10
                $post_data['value_b'] = $paymentData['amount'];
            } elseif ($paymentType == 'customer_package_payment') {
                $customer_package = CustomerPackage::findOrFail($paymentData['customer_package_id']);
                $post_data['total_amount'] = $customer_package->amount; # You cant not pay less than 10
                $post_data['value_b'] = $paymentData['customer_package_id'];
            } elseif ($paymentType == 'seller_package_payment') {
                $seller_package = SellerPackage::findOrFail($paymentData['seller_package_id']);
                $post_data['total_amount'] = $seller_package->amount; # You cant not pay less than 10
                $post_data['value_b'] = $paymentData['seller_package_id'];
            }
            
            $post_data['value_c'] = $paymentType;
            $post_data['value_d'] = $userID;

            # CUSTOMER INFORMATION
            $user = Auth::user();
            $post_data['cus_name'] = $user->name;
            $post_data['cus_add1'] = $user->address;
            $post_data['cus_city'] = $user->city;
            $post_data['cus_postcode'] = $user->postal_code;
            $post_data['cus_country'] = $user->country;
            $post_data['cus_phone'] = $user->phone;
            $post_data['cus_email'] = $user->email;
        }

        $server_name = $request->root() . "/";
        $post_data['success_url'] = $server_name . "sslcommerz/success";
        $post_data['fail_url'] = $server_name . "sslcommerz/fail";
        $post_data['cancel_url'] = $server_name . "sslcommerz/cancel";
        //dd($post_data);
        # SHIPMENT INFORMATION
        // $post_data['ship_name'] = 'ship_name';
        // $post_data['ship_add1 '] = 'Ship_add1';
        // $post_data['ship_add2'] = "";
        // $post_data['ship_city'] = "";
        // $post_data['ship_state'] = "";
        // $post_data['ship_postcode'] = "";
        // $post_data['ship_country'] = "Bangladesh";

        # OPTIONAL PARAMETERS
        // $post_data['value_a'] = "ref001";
        // $post_data['value_b'] = "ref002";
        // $post_data['value_c'] = "ref003";
        // $post_data['value_d'] = "ref004";

        $sslc = new SSLCommerz();

        # initiate(Transaction Data , false: Redirect to SSLCOMMERZ gateway/ true: Show all the Payement gateway here )
        $payment_options = $sslc->initiate($post_data, false);
        if (!is_array($payment_options)) {
            print_r($payment_options);
            $payment_options = array();
        }
    }

    /**
     * Security (SEC-15): this callback used to trust the POST body completely:
     * value_b (order id / wallet amount / package id) and value_d (user id to
     * log in as) were applied without asking SSLCommerz whether any payment
     * happened. Now:
     *  1. the expected tran_id and amount are rebuilt from server-side data,
     *  2. the transaction is validated with SSLCommerz (signature + validation
     *     API, status VALID/VALIDATED, matching tran_id/amount/currency),
     *  3. each val_id can be applied only once (replay protection),
     *  4. only then is the payment applied (and, for flows that need a
     *     session, the payer whose user id is bound into tran_id logged in).
     */
    public function success(Request $request)
    {
        $type = (string) $request->value_c;
        $userId = (int) $request->value_d;

        $expected = $this->expectedTransaction($type, $request->value_b, $userId);
        if ($expected === null || !hash_equals($expected['tran_id'], (string) $request->tran_id)) {
            return $this->rejectCallback();
        }

        $sslc = new SSLCommerz();
        if ($sslc->orderValidate($expected['tran_id'], $expected['amount'], 'BDT', $request->all()) !== true) {
            return $this->rejectCallback();
        }

        if (!app(PaymentCallbackGuard::class)->claim('sslcommerz', (string) $request->val_id, $type, $userId ?: null, $expected['amount'])) {
            flash(translate('This payment has already been processed'))->warning();
            return redirect()->route('home');
        }

        $payment = json_encode($request->all());
        $data['payment_method'] = 'sslcommerz';

        switch ($type) {
            case 'cart_payment':
                return (new CheckoutController)->checkout_done($expected['record']->id, $payment);
            case 'order_re_payment':
                $data['order_id'] = $expected['record']->id;
                Auth::login($expected['user']);
                return (new CheckoutController)->orderRePaymentDone($data, $payment);
            case 'wallet_payment':
                $data['amount'] = $expected['amount'];
                Auth::login($expected['user']);
                return (new WalletController)->wallet_payment_done($data, $payment);
            case 'customer_package_payment':
                $data['customer_package_id'] = $expected['record']->id;
                Auth::login($expected['user']);
                return (new CustomerPackageController)->purchase_payment_done($data, $payment);
            case 'seller_package_payment':
                Auth::login($expected['user']);
                return (new SellerPackageController)->purchase_payment_done(json_decode($expected['record']->id), $payment);
        }

        return $this->rejectCallback();
    }

    /**
     * Rebuilds the tran_id and amount that pay() sent to SSLCommerz, using only
     * server-side records. Returns null when the referenced record is invalid.
     */
    private function expectedTransaction(string $type, $valueB, int $userId): ?array
    {
        $userTranId = substr(md5((string) $userId), 0, 10);
        $user = $userId > 0 ? User::find($userId) : null;

        switch ($type) {
            case 'cart_payment':
                $combined = CombinedOrder::find((int) $valueB);
                return $combined ? [
                    'tran_id' => substr(md5((string) $combined->id), 0, 10),
                    'amount' => (float) $combined->grand_total,
                    'record' => $combined,
                    'user' => null,
                ] : null;
            case 'order_re_payment':
                $order = Order::find((int) $valueB);
                return ($order && $user && (int) $order->user_id === $user->id) ? [
                    'tran_id' => $userTranId, 'amount' => (float) $order->grand_total, 'record' => $order, 'user' => $user,
                ] : null;
            case 'wallet_payment':
                $amount = (float) $valueB;
                return ($user && $amount > 0) ? [
                    'tran_id' => $userTranId, 'amount' => $amount, 'record' => null, 'user' => $user,
                ] : null;
            case 'customer_package_payment':
                $package = CustomerPackage::find((int) $valueB);
                return ($package && $user) ? [
                    'tran_id' => $userTranId, 'amount' => (float) $package->amount, 'record' => $package, 'user' => $user,
                ] : null;
            case 'seller_package_payment':
                $package = SellerPackage::find((int) $valueB);
                return ($package && $user) ? [
                    'tran_id' => $userTranId, 'amount' => (float) $package->amount, 'record' => $package, 'user' => $user,
                ] : null;
        }

        return null;
    }

    private function rejectCallback()
    {
        flash(translate('Payment could not be verified'))->error();
        return redirect()->route('home');
    }

    public function fail(Request $request)
    {
        $request->session()->forget('order_id');
        $request->session()->forget('payment_data');
        flash(translate('Payment Failed'))->warning();
        return redirect()->route('home');
    }

    public function cancel(Request $request)
    {
        $request->session()->forget('order_id');
        $request->session()->forget('payment_data');
        flash(translate('Payment cancelled'))->error();
        return redirect()->route('home');
    }

    public function ipn(Request $request)
    {
        #Received all the payement information from the gateway
        if ($request->input('tran_id')) #Check transation id is posted or not.
        {

            $tran_id = $request->input('tran_id');

            #Check order status in order tabel against the transaction id or order id.
            $combined_order = CombinedOrder::findOrFail($request->session()->get('combined_order_id'));

            if ($order->payment_status == 'Pending') {
                $sslc = new SSLCommerz();
                $validation = $sslc->orderValidate($tran_id, $order->grand_total, 'BDT', $request->all());
                if ($validation == TRUE) {
                    /*
                        That means IPN worked. Here you need to update order status
                        in order table as Processing or Complete.
                        Here you can also sent sms or email for successfull transaction to customer
                        */
                    echo "Transaction is successfully Complete";
                } else {
                    /*
                        That means IPN worked, but Transation validation failed.
                        Here you need to update order status as Failed in order table.
                        */

                    echo "validation Fail";
                }
            }
        } else {
            echo "Inavalid Data";
        }
    }
}
