<?php

namespace Database\Seeders;

use App\Models\CallMinutePack;
use App\Models\CallNumber;
use App\Models\CallPackage;
use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * Call Center starter data. Idempotent: running it twice changes nothing, and it
 * never overwrites a value an admin already edited.
 *
 *   php artisan db:seed --class=CallCenterSeeder
 *
 * Packages, minute packs and fees are SAMPLE values from the approved prototype;
 * the admin changes them later. The five dev numbers are seeded outside production only.
 */
class CallCenterSeeder extends Seeder
{
    public function run(): void
    {
        $packages = [
            ['key' => 'small', 'name' => 'স্মল', 'price_monthly' => 800, 'staff_limit' => 3, 'is_contact_only' => false, 'is_popular' => false, 'sort' => 1,
                'features' => ['৩ জন স্টাফ পর্যন্ত', 'অর্ডার কল ও কলব্যাক', 'স্টাফ ও মালিকের রিপোর্ট']],
            ['key' => 'medium', 'name' => 'মিডিয়াম', 'price_monthly' => 2000, 'staff_limit' => 10, 'is_contact_only' => false, 'is_popular' => true, 'sort' => 2,
                'features' => ['১০ জন স্টাফ পর্যন্ত', 'অর্ডার কল ও কলব্যাক', 'স্টাফ ও মালিকের রিপোর্ট']],
            ['key' => 'contact', 'name' => 'আরও বেশি স্টাফ', 'price_monthly' => null, 'staff_limit' => null, 'is_contact_only' => true, 'is_popular' => false, 'sort' => 3,
                'features' => ['১০ জনের বেশি স্টাফ', 'আপনার প্রয়োজন অনুযায়ী প্যাকেজ']],
        ];
        foreach ($packages as $p) {
            CallPackage::firstOrCreate(['key' => $p['key']], $p);
        }

        foreach ([['Micro', 350, false], ['Starter', 500, false], ['Growth', 1000, true], ['Business', 1500, false], ['Scale', 2100, false]] as $i => [$name, $amount, $featured]) {
            CallMinutePack::firstOrCreate(['name' => $name], ['amount' => $amount, 'is_featured' => $featured, 'sort' => $i + 1]);
        }

        // Platform settings (number settings are stored as numbers, phone numbers as text).
        foreach ([
            ['callcenter.install_fee', 300, 'number'],
            ['callcenter.pay.bkash', '01711-000000', 'string'],
            ['callcenter.pay.nagad', '01911-000000', 'string'],
            ['callcenter.default_announcement', 'আসসালামু আলাইকুম, আপনি আমাদের দোকান থেকে অর্ডার করেছেন। কনফার্ম করতে ১ চাপুন, অর্ডার করেননি হলে ২ চাপুন।', 'string'],
        ] as [$key, $value, $type]) {
            Setting::firstOrCreate(['key' => $key], ['value' => (string) $value, 'type' => $type, 'group' => 'callcenter']);
        }

        if (! app()->environment('production')) {
            foreach ([['09639224864', 500], ['09639224871', 500], ['09639224885', 500], ['09639224893', 500], ['09639224907', 550]] as [$number, $fee]) {
                CallNumber::firstOrCreate(['number' => $number], ['status' => CallNumber::AVAILABLE, 'fee' => $fee]);
            }
        }
    }
}
