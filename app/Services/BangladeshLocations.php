<?php

namespace App\Services;

use App\Models\City;
use App\Models\CityTranslation;
use App\Models\Country;
use App\Models\State;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The 64 districts of Bangladesh as shipping cities (country -> city ->
 * optional thana/area), grouped under the 8 divisions as states. Safe to
 * run again: existing rows are matched by name and only switched on.
 */
class BangladeshLocations
{
    /** division => [district => Bangla name] */
    public const DISTRICTS = [
        'Barishal' => ['Barguna' => 'বরগুনা', 'Barishal' => 'বরিশাল', 'Bhola' => 'ভোলা', 'Jhalokathi' => 'ঝালকাঠি',
            'Patuakhali' => 'পটুয়াখালী', 'Pirojpur' => 'পিরোজপুর'],
        'Chattogram' => ['Bandarban' => 'বান্দরবান', 'Brahmanbaria' => 'ব্রাহ্মণবাড়িয়া', 'Chandpur' => 'চাঁদপুর',
            'Chattogram' => 'চট্টগ্রাম', "Cox's Bazar" => 'কক্সবাজার', 'Cumilla' => 'কুমিল্লা', 'Feni' => 'ফেনী',
            'Khagrachhari' => 'খাগড়াছড়ি', 'Lakshmipur' => 'লক্ষ্মীপুর', 'Noakhali' => 'নোয়াখালী', 'Rangamati' => 'রাঙ্গামাটি'],
        'Dhaka' => ['Dhaka' => 'ঢাকা', 'Faridpur' => 'ফরিদপুর', 'Gazipur' => 'গাজীপুর', 'Gopalganj' => 'গোপালগঞ্জ',
            'Kishoreganj' => 'কিশোরগঞ্জ', 'Madaripur' => 'মাদারীপুর', 'Manikganj' => 'মানিকগঞ্জ', 'Munshiganj' => 'মুন্সিগঞ্জ',
            'Narayanganj' => 'নারায়ণগঞ্জ', 'Narsingdi' => 'নরসিংদী', 'Rajbari' => 'রাজবাড়ী', 'Shariatpur' => 'শরীয়তপুর',
            'Tangail' => 'টাঙ্গাইল'],
        'Khulna' => ['Bagerhat' => 'বাগেরহাট', 'Chuadanga' => 'চুয়াডাঙ্গা', 'Jashore' => 'যশোর', 'Jhenaidah' => 'ঝিনাইদহ',
            'Khulna' => 'খুলনা', 'Kushtia' => 'কুষ্টিয়া', 'Magura' => 'মাগুরা', 'Meherpur' => 'মেহেরপুর', 'Narail' => 'নড়াইল',
            'Satkhira' => 'সাতক্ষীরা'],
        'Mymensingh' => ['Jamalpur' => 'জামালপুর', 'Mymensingh' => 'ময়মনসিংহ', 'Netrokona' => 'নেত্রকোণা', 'Sherpur' => 'শেরপুর'],
        'Rajshahi' => ['Bogura' => 'বগুড়া', 'Chapainawabganj' => 'চাঁপাইনবাবগঞ্জ', 'Joypurhat' => 'জয়পুরহাট', 'Naogaon' => 'নওগাঁ',
            'Natore' => 'নাটোর', 'Pabna' => 'পাবনা', 'Rajshahi' => 'রাজশাহী', 'Sirajganj' => 'সিরাজগঞ্জ'],
        'Rangpur' => ['Dinajpur' => 'দিনাজপুর', 'Gaibandha' => 'গাইবান্ধা', 'Kurigram' => 'কুড়িগ্রাম', 'Lalmonirhat' => 'লালমনিরহাট',
            'Nilphamari' => 'নীলফামারী', 'Panchagarh' => 'পঞ্চগড়', 'Rangpur' => 'রংপুর', 'Thakurgaon' => 'ঠাকুরগাঁও'],
        'Sylhet' => ['Habiganj' => 'হবিগঞ্জ', 'Moulvibazar' => 'মৌলভীবাজার', 'Sunamganj' => 'সুনামগঞ্জ', 'Sylhet' => 'সিলেট'],
    ];

    /** Language code of Bangla in this shop's languages table. */
    private const BANGLA = 'bd';

    /**
     * @param bool $exclusive also switch off every other country and every
     *                        other Bangladeshi city (deliver only to these).
     * @return array{country_id:int, created:int, enabled:int, dhaka_city_id:int}
     */
    public static function install(bool $exclusive = false): array
    {
        return DB::transaction(function () use ($exclusive) {
            $country = Country::where('code', 'BD')->first();
            if ($country == null) {
                $country = new Country();
                $country->code = 'BD';
                $country->name = 'Bangladesh';
                $country->zone_id = 0;
            }
            $country->status = 1;
            $country->save();

            if ($exclusive) {
                Country::where('id', '!=', $country->id)->update(['status' => 0]);
            }

            $created = 0;
            $enabled = 0;
            $keep = [];
            $dhakaId = null;

            foreach (self::DISTRICTS as $division => $districts) {
                $state = State::where('country_id', $country->id)->where('name', $division)->first();
                if ($state == null) {
                    $state = new State();
                    $state->name = $division;
                    $state->country_id = $country->id;
                }
                $state->status = 1;
                $state->save();

                foreach ($districts as $name => $bangla) {
                    $city = City::where('country_id', $country->id)->where('name', $name)->first();
                    if ($city == null) {
                        $city = new City();
                        $city->name = $name;
                        $city->country_id = $country->id;
                        $city->cost = 0;
                        $created++;
                    } elseif ($city->status != 1) {
                        $enabled++;
                    }
                    $city->state_id = $state->id;
                    $city->status = 1;
                    $city->save();

                    CityTranslation::updateOrCreate(['city_id' => $city->id, 'lang' => self::BANGLA], ['name' => $bangla]);

                    $keep[] = $city->id;
                    if ($name == 'Dhaka') {
                        $dhakaId = $city->id;
                    }
                }
            }

            if ($exclusive) {
                City::where('country_id', $country->id)->whereNotIn('id', $keep)->update(['status' => 0]);
            }

            // Districts are picked straight from the country (no state step).
            MinimalCheckout::saveSetting('has_state', 0);

            // First install: Dhaka district counts as "inside Dhaka".
            $zone = json_decode((string) get_setting('dhaka_zone_city_ids'), true);
            if (empty($zone)) {
                MinimalCheckout::saveSetting('dhaka_zone_city_ids', json_encode([$dhakaId]));
            }

            Cache::forget('business_settings');

            return ['country_id' => $country->id, 'created' => $created, 'enabled' => $enabled, 'dhaka_city_id' => $dhakaId];
        });
    }
}
