<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown inside the wallet payment transaction to roll it back while
 * carrying the JSON response that should be returned to the client.
 */
class WalletPaymentAborted extends RuntimeException
{
    public function __construct(public $response)
    {
        parent::__construct('Wallet payment aborted');
    }
}
