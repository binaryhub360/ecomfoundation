<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Aborts web order placement (after the transaction has been rolled back)
 * and sends the customer back to the cart with a message.
 *
 * Previously OrderController::store called redirect()->send() and returned,
 * so CheckoutController::checkout carried on: it deleted the cart and could
 * start a payment for a stale combined_order_id still in the session.
 */
class OrderPlacementFailed extends RuntimeException
{
    public function render($request)
    {
        flash($this->getMessage())->warning();

        return redirect()->route('cart');
    }
}
