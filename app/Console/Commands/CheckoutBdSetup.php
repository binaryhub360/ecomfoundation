<?php

namespace App\Console\Commands;

use App\Services\BangladeshLocations;
use App\Services\MinimalCheckout;
use Illuminate\Console\Command;

/**
 * Same as the "Set up Bangladesh" button on Admin > Shipping > Checkout &
 * Delivery Charge.
 */
class CheckoutBdSetup extends Command
{
    protected $signature = 'checkout:bd-setup
                            {--exclusive : Deliver only to Bangladesh: switch off other countries and other BD cities}
                            {--defaults : Also switch on the one-page checkout with inside/outside Dhaka delivery charges}';

    protected $description = 'Add the 64 districts of Bangladesh as delivery locations (and optionally the minimal checkout defaults)';

    public function handle(): int
    {
        $result = BangladeshLocations::install((bool) $this->option('exclusive'));
        $this->info("Bangladesh districts ready: {$result['created']} added, {$result['enabled']} switched on.");

        if ($this->option('defaults')) {
            foreach (MinimalCheckout::applyRecommendedDefaults() as $type => $value) {
                $this->line("  {$type} = {$value}");
            }
            $this->info('Minimal checkout switched on.');
        }

        return self::SUCCESS;
    }
}
