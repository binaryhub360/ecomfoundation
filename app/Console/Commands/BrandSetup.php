<?php

namespace App\Console\Commands;

use App\Services\BrandLogo;
use App\Services\MinimalCheckout;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Fills the website name and motto when empty, draws the logo from them and
 * installs the bag favicon as the Site Icon when none is set. Both texts are
 * edited later at Admin > Website Setup > System Setup, which redraws the logo.
 */
class BrandSetup extends Command
{
    protected $signature = 'brand:setup
                            {--name=Ecom Foundation : Website name to use when none is set}
                            {--motto=Shop all of Bangladesh : Site motto to use when none is set}';

    protected $description = 'Set the default website name and motto, draw the logo and install the favicon';

    public function handle(): int
    {
        $defaults = [
            'website_name' => (string) $this->option('name'),
            'site_name' => (string) $this->option('name'),
            'site_motto' => (string) $this->option('motto'),
        ];
        foreach ($defaults as $type => $value) {
            if (trim((string) get_setting($type)) === '') {
                MinimalCheckout::saveSetting($type, $value);
                $this->line("  {$type} = {$value}");
            }
        }
        Cache::forget('business_settings');

        BrandLogo::installStaticLogo();
        $this->line('  Stock logo replaced: public/assets/img/logo.png');

        if (!BrandLogo::generate()) {
            $this->error('The logo could not be drawn (see the log). The built-in logo stays in use.');
            return self::FAILURE;
        }
        $this->info('Logo drawn: public/' . BrandLogo::PATH . ' (' . BrandLogo::name() . ' / ' . BrandLogo::motto() . ')');

        $id = BrandLogo::installFavicon();
        $this->info($id ? "Favicon installed as Site Icon (upload #{$id})." : 'A Site Icon is already set; favicon left as it is.');

        return self::SUCCESS;
    }
}
