<?php

namespace App\Services;

/**
 * Parses and validates Bangladeshi customer names, phones, and 5-part rural/urban
 * delivery addresses across messy, unlabelled, broken-spelling messages
 * (especially from rural TikTok & Facebook buyers).
 *
 * Mandatory 5 fields for order confirmation:
 *   1. Customer real name (never synthetic handles like "user1482232415156" or "suraf000")
 *   2. 11-digit BD mobile phone (including Bangla digits, dashes, or spaced digits)
 *   3. Village / Area / Bazar / Para / House-Road
 *   4. Thana / Upazila (police thana & rural spelling aware — NEVER dropped!)
 *   5. District (all 64 districts of Bangladesh + rural spellings)
 */
class RuralAddressParser
{
    /** @var array<string, list<string>> Canonical Bangla district => matching patterns (Bangla + English + rural spellings) */
    public const DISTRICTS = [
        'ঢাকা' => ['ঢাকা', 'dhaka', 'daka'],
        'গাজীপুর' => ['গাজীপুর', 'গাজিপুর', 'gazipur', 'gajipur'],
        'নারায়ণগঞ্জ' => ['নারায়ণগঞ্জ', 'নারায়নগঞ্জ', 'নারায়নগঞ্জ', 'নারায়ণগঞ্জ', 'narayanganj', 'narayangonj'],
        'নরসিংদী' => ['নরসিংদী', 'নরসিংদি', 'নরসিন্ধি', 'narsingdi', 'norshingdi'],
        'মানিকগঞ্জ' => ['মানিকগঞ্জ', 'মানিকগন্জ', 'manikganj', 'manikgonj'],
        'মুন্সিগঞ্জ' => ['মুন্সিগঞ্জ', 'মুন্সীগঞ্জ', 'munshiganj', 'munsigonj'],
        'টাঙ্গাইল' => ['টাঙ্গাইল', 'টাংগাইল', 'tangail'],
        'কিশোরগঞ্জ' => ['কিশোরগঞ্জ', 'কিশোরগন্জ', 'kishoreganj', 'kishoregonj', 'kishorganj'],
        'ফরিদপুর' => ['ফরিদপুর', 'faridpur', 'foridpur'],
        'মাদারীপুর' => ['মাদারীপুর', 'মাদারিপুর', 'madaripur'],
        'শরীয়তপুর' => ['শরীয়তপুর', 'শরিয়তপুর', 'শরিয়তপুর', 'shariatpur', 'shoriotpur'],
        'গোপালগঞ্জ' => ['গোপালগঞ্জ', 'gopalganj', 'gopalgonj'],
        'রাজবাড়ী' => ['রাজবাড়ী', 'রাজবাড়ি', 'রাজবারি', 'rajbari'],
        'চট্টগ্রাম' => ['চট্টগ্রাম', 'চট্রগ্রাম', 'চিটাগং', 'চিটাগাং', 'chattogram', 'chittagong', 'ctg'],
        'কক্সবাজার' => ['কক্সবাজার', 'কক্স বাজার', 'coxs bazar', "cox's bazar", 'coxsbazar', 'cox bazar'],
        'কুমিল্লা' => ['কুমিল্লা', 'comilla', 'cumilla'],
        'ব্রাহ্মণবাড়িয়া' => ['ব্রাহ্মণবাড়িয়া', 'ব্রাহ্মনবাড়িয়া', 'ব্রাহ্মণবাড়িয়া', 'বি বাড়িয়া', 'বি-বাড়িয়া', 'brahmanbaria', 'b baria', 'bbaria'],
        'চাঁদপুর' => ['চাঁদপুর', 'চাদপুর', 'chandpur', 'chadpur'],
        'নোয়াখালী' => ['নোয়াখালী', 'নোয়াখালি', 'নোয়াখালী', 'নোয়াখালি', 'noakhali', 'nowakhali'],
        'ফেনী' => ['ফেনী', 'ফেনি', 'feni', 'pheni'],
        'লক্ষ্মীপুর' => ['লক্ষ্মীপুর', 'লক্ষীপুর', 'লক্ষিপুর', 'lakshmipur', 'laxmipur', 'lokkhipur'],
        'রাঙ্গামাটি' => ['রাঙ্গামাটি', 'রাঙামাটি', 'rangamati'],
        'বান্দরবান' => ['বান্দরবান', 'বান্দরবন', 'bandarban'],
        'খাগড়াছড়ি' => ['খাগড়াছড়ি', 'খাগরাছড়ি', 'খাগড়াছড়ি', 'khagrachari', 'khagrachhari'],
        'সিলেট' => ['সিলেট', 'sylhet', 'sylet'],
        'মৌলভীবাজার' => ['মৌলভীবাজার', 'মৌলভিবাজার', 'moulvibazar', 'maulvibazar'],
        'হবিগঞ্জ' => ['হবিগঞ্জ', 'habiganj', 'hobiganj', 'hobigonj'],
        'সুনামগঞ্জ' => ['সুনামগঞ্জ', 'sunamganj', 'sunamgonj'],
        'রাজশাহী' => ['রাজশাহী', 'রাজশাহি', 'rajshahi'],
        'বগুড়া' => ['বগুড়া', 'বগুরা', 'বগুড়া', 'bogura', 'bogra'],
        'পাবনা' => ['পাবনা', 'pabna'],
        'সিরাজগঞ্জ' => ['সিরাজগঞ্জ', 'সিরাজগন্জ', 'sirajganj', 'sirajgonj'],
        'নাটোর' => ['নাটোর', 'নাতোর', 'natore', 'nator'],
        'নওগাঁ' => ['নওগাঁ', 'নওগা', 'নওগাঁও', 'naogaon', 'nowgaon'],
        'চাঁপাইনবাবগঞ্জ' => ['চাঁপাইনবাবগঞ্জ', 'চাপাইনবাবগঞ্জ', 'নবাবগঞ্জ', 'chapainawabganj', 'chapai nawabganj'],
        'জয়পুরহাট' => ['জয়পুরহাট', 'জয়পুরহাট', 'joypurhat', 'jaipurhat'],
        'রংপুর' => ['রংপুর', 'rangpur', 'rongpur'],
        'দিনাজপুর' => ['দিনাজপুর', 'dinajpur'],
        'গাইবান্ধা' => ['গাইবান্ধা', 'গাইবান্দা', 'gaibandha', 'gaibanda'],
        'কুড়িগ্রাম' => ['কুড়িগ্রাম', 'কুরিগ্রাম', 'কুড়িগ্রাম', 'kurigram'],
        'লালমনিরহাট' => ['লালমনিরহাট', 'lalmonirhat'],
        'নীলফামারী' => ['নীলফামারী', 'নীলফামারি', 'নিলফামারি', 'nilphamari'],
        'পঞ্চগড়' => ['পঞ্চগড়', 'পঞ্চগর', 'পঞ্চগড়', 'panchagarh', 'ponchogor'],
        'ঠাকুরগাঁও' => ['ঠাকুরগাঁও', 'ঠাকুরগাও', 'ঠাকুরগাঁ', 'thakurgaon'],
        'খুলনা' => ['খুলনা', 'khulna'],
        'যশোর' => ['যশোর', 'জশোর', 'jessore', 'jashore'],
        'সাতক্ষীরা' => ['সাতক্ষীরা', 'সাতক্ষিরা', 'সাতখিরা', 'satkhira'],
        'বাগেরহাট' => ['বাগেরহাট', 'bagerhat'],
        'নড়াইল' => ['নড়াইল', 'নরাইল', 'নড়াইল', 'narail', 'norail'],
        'মাগুরা' => ['মাগুরা', 'magura'],
        'ঝিনাইদহ' => ['ঝিনাইদহ', 'জিনাইদহ', 'ঝিনাইদা', 'jhenaidah', 'jhinaidah', 'jhenaidaha'],
        'কুষ্টিয়া' => ['কুষ্টিয়া', 'কুষ্টিয়া', 'কুস্টিয়া', 'kushtia', 'kustia'],
        'চুয়াডাঙ্গা' => ['চুয়াডাঙ্গা', 'চুয়াডাঙ্গা', 'চুয়াডাংগা', 'chuadanga'],
        'মেহেরপুর' => ['মেহেরপুর', 'meherpur'],
        'বরিশাল' => ['বরিশাল', 'barishal', 'barisal'],
        'পটুয়াখালী' => ['পটুয়াখালী', 'পটুয়াখালি', 'পটুয়াখালী', 'পটুয়াখালি', 'patuakhali', 'potuakhali'],
        'ভোলা' => ['ভোলা', 'bhola', 'vola'],
        'বরগুনা' => ['বরগুনা', 'barguna', 'borguna'],
        'পিরোজপুর' => ['পিরোজপুর', 'পিরিজপুর', 'পিরজপুর', 'pirojpur', 'perojpur', 'pirijpur'],
        'ঝালকাঠি' => ['ঝালকাঠি', 'ঝালকাটি', 'jhalokati', 'jhalakathi', 'jhalokathi'],
        'ময়মনসিংহ' => ['ময়মনসিংহ', 'ময়মনসিংহ', 'ময়মনসিং', 'ময়মনসিং', 'mymensingh', 'moymonshing'],
        'জামালপুর' => ['জামালপুর', 'jamalpur'],
        'শেরপুর' => ['শেরপুর', 'sherpur'],
        'নেত্রকোণা' => ['নেত্রকোণা', 'নেত্রকোনা', 'netrokona', 'netrakona'],
    ];

    /** Canonical Bangla district => Canonical English district (matching OrderService::DISTRICTS). */
    public const DISTRICT_EN_MAP = [
        'ঢাকা' => 'Dhaka', 'গাজীপুর' => 'Gazipur', 'নারায়ণগঞ্জ' => 'Narayanganj', 'নরসিংদী' => 'Narsingdi',
        'মানিকগঞ্জ' => 'Manikganj', 'মুন্সিগঞ্জ' => 'Munshiganj', 'টাঙ্গাইল' => 'Tangail', 'কিশোরগঞ্জ' => 'Kishoreganj',
        'ফরিদপুর' => 'Faridpur', 'মাদারীপুর' => 'Madaripur', 'শরীয়তপুর' => 'Shariatpur', 'গোপালগঞ্জ' => 'Gopalganj',
        'রাজবাড়ী' => 'Rajbari', 'চট্টগ্রাম' => 'Chattogram', 'কক্সবাজার' => 'Cox\'s Bazar', 'কুমিল্লা' => 'Cumilla',
        'ব্রাহ্মণবাড়িয়া' => 'Brahmanbaria', 'চাঁদপুর' => 'Chandpur', 'নোয়াখালী' => 'Noakhali', 'ফেনী' => 'Feni',
        'লক্ষ্মীপুর' => 'Lakshmipur', 'রাঙ্গামাটি' => 'Rangamati', 'বান্দরবান' => 'Bandarban', 'খাগড়াছড়ি' => 'Khagrachhari',
        'সিলেট' => 'Sylhet', 'মৌলভীবাজার' => 'Moulvibazar', 'হবিগঞ্জ' => 'Habiganj', 'সুনামগঞ্জ' => 'Sunamganj',
        'রাজশাহী' => 'Rajshahi', 'বগুড়া' => 'Bogura', 'পাবনা' => 'Pabna', 'সিরাজগঞ্জ' => 'Sirajganj',
        'নাটোর' => 'Natore', 'নওগাঁ' => 'Naogaon', 'চাঁপাইনবাবগঞ্জ' => 'Chapainawabganj', 'জয়পুরহাট' => 'Joypurhat',
        'রংপুর' => 'Rangpur', 'দিনাজপুর' => 'Dinajpur', 'গাইবান্ধা' => 'Gaibandha', 'কুড়িগ্রাম' => 'Kurigram',
        'লালমনিরহাট' => 'Lalmonirhat', 'নীলফামারী' => 'Nilphamari', 'পঞ্চগড়' => 'Panchagarh', 'ঠাকুরগাঁও' => 'Thakurgaon',
        'খুলনা' => 'Khulna', 'যশোর' => 'Jashore', 'সাতক্ষীরা' => 'Satkhira', 'বাগেরহাট' => 'Bagerhat',
        'নড়াইল' => 'Narail', 'মাগুরা' => 'Magura', 'ঝিনাইদহ' => 'Jhenaidah', 'কুষ্টিয়া' => 'Kushtia',
        'চুয়াডাঙ্গা' => 'Chuadanga', 'মেহেরপুর' => 'Meherpur', 'বরিশাল' => 'Barishal', 'পটুয়াখালী' => 'Patuakhali',
        'ভোলা' => 'Bhola', 'বরগুনা' => 'Barguna', 'পিরোজপুর' => 'Pirojpur', 'ঝালকাঠি' => 'Jhalokati',
        'ময়মনসিংহ' => 'Mymensingh', 'জামালপুর' => 'Jamalpur', 'শেরপুর' => 'Sherpur', 'নেত্রকোণা' => 'Netrokona',
    ];

    /**
     * Major Bangladesh police thanas & upazilas (including rural spellings) => [canonical thana, canonical district|null].
     * Enables recognising thanas like "মাথবদী" (মাধবদী, নরসিংদী), "মঠবাড়িয়া" (পিরোজপুর),
     * "আকবরশা" (আকবরশাহ, চট্টগ্রাম), "কয়রা" (খুলনা) even WITHOUT the word "থানা" before them!
     *
     * @var array<string, array{thana: string, district: ?string}>
     */
    public const KNOWN_THANAS = [
        // Chapainawabganj (including Gomostapur & Rohanpur)
        'গোমস্তাপুর' => ['thana' => 'গোমস্তাপুর', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'গোমস্তপুর' => ['thana' => 'গোমস্তাপুর', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'gomostapur' => ['thana' => 'গোমস্তাপুর', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'gomastapur' => ['thana' => 'গোমস্তাপুর', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'রহনপুর' => ['thana' => 'গোমস্তাপুর', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'rohanpur' => ['thana' => 'গোমস্তাপুর', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'নাচোল' => ['thana' => 'নাচোল', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'nachole' => ['thana' => 'নাচোল', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'ভোলাহাট' => ['thana' => 'ভোলাহাট', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'bholahat' => ['thana' => 'ভোলাহাট', 'district' => 'চাঁপাইনবাবগঞ্জ'],
        'শিবগঞ্জ' => ['thana' => 'শিবগঞ্জ', 'district' => 'চাঁপাইনবাবগঞ্জ'],

        // Narsingdi (including Madhabdi police thana & rural spelling মাথবদী)
        'মাথবদী' => ['thana' => 'মাধবদী', 'district' => 'নরসিংদী'],
        'মাথবদি' => ['thana' => 'মাধবদী', 'district' => 'নরসিংদী'],
        'মাধবদী' => ['thana' => 'মাধবদী', 'district' => 'নরসিংদী'],
        'মাধবদি' => ['thana' => 'মাধবদী', 'district' => 'নরসিংদী'],
        'madhabdi' => ['thana' => 'মাধবদী', 'district' => 'নরসিংদী'],
        'mathbadi' => ['thana' => 'মাধবদী', 'district' => 'নরসিংদী'],
        'madhobdi' => ['thana' => 'মাধবদী', 'district' => 'নরসিংদী'],
        'পলাশ' => ['thana' => 'পলাশ', 'district' => 'নরসিংদী'],
        'শিবপুর' => ['thana' => 'শিবপুর', 'district' => 'নরসিংদী'],
        'মনোহরদী' => ['thana' => 'মনোহরদী', 'district' => 'নরসিংদী'],
        'রায়পুরা' => ['thana' => 'রায়পুরা', 'district' => 'নরসিংদী'],
        'রায়পুরা' => ['thana' => 'রায়পুরা', 'district' => 'নরসিংদী'],
        'বেলাবো' => ['thana' => 'বেলাবো', 'district' => 'নরসিংদী'],

        // Pirojpur
        'মঠবাড়িয়া' => ['thana' => 'মঠবাড়িয়া', 'district' => 'পিরোজপুর'],
        'মঠবাড়িয়া' => ['thana' => 'মঠবাড়িয়া', 'district' => 'পিরোজপুর'],
        'মঠবারিয়া' => ['thana' => 'মঠবাড়িয়া', 'district' => 'পিরোজপুর'],
        'মঠবারিয়া' => ['thana' => 'মঠবাড়িয়া', 'district' => 'পিরোজপুর'],
        'mathbaria' => ['thana' => 'মঠবাড়িয়া', 'district' => 'পিরোজপুর'],
        'mothbaria' => ['thana' => 'মঠবাড়িয়া', 'district' => 'পিরোজপুর'],
        'ভাণ্ডারিয়া' => ['thana' => 'ভাণ্ডারিয়া', 'district' => 'পিরোজপুর'],
        'ভান্ডারিয়া' => ['thana' => 'ভাণ্ডারিয়া', 'district' => 'পিরোজপুর'],
        'নাজিরপুর' => ['thana' => 'নাজিরপুর', 'district' => 'পিরোজপুর'],
        'নেছারাবাদ' => ['thana' => 'নেছারাবাদ', 'district' => 'পিরোজপুর'],
        'স্বরূপকাঠি' => ['thana' => 'স্বরূপকাঠি', 'district' => 'পিরোজপুর'],
        'ইন্দুরকানী' => ['thana' => 'ইন্দুরকানী', 'district' => 'পিরোজপুর'],

        // Khulna
        'কয়রা' => ['thana' => 'কয়রা', 'district' => 'খুলনা'],
        'কয়রা' => ['thana' => 'কয়রা', 'district' => 'খুলনা'],
        'koyra' => ['thana' => 'কয়রা', 'district' => 'খুলনা'],
        'koira' => ['thana' => 'কয়রা', 'district' => 'খুলনা'],
        'দাকোপ' => ['thana' => 'দাকোপ', 'district' => 'খুলনা'],
        'বটিয়াঘাটা' => ['thana' => 'বটিয়াঘাটা', 'district' => 'খুলনা'],
        'ডুমুরিয়া' => ['thana' => 'ডুমুরিয়া', 'district' => 'খুলনা'],
        'ফুলতলা' => ['thana' => 'ফুলতলা', 'district' => 'খুলনা'],
        'পাইকগাছা' => ['thana' => 'পাইকগাছা', 'district' => 'খুলনা'],
        'রূপসা' => ['thana' => 'রূপসা', 'district' => 'খুলনা'],
        'তেরখাদা' => ['thana' => 'তেরখাদা', 'district' => 'খুলনা'],
        'দিঘলিয়া' => ['thana' => 'দিঘলিয়া', 'district' => 'খুলনা'],

        // Chattogram
        'আকবরশাহ' => ['thana' => 'আকবরশাহ', 'district' => 'চট্টগ্রাম'],
        'আকবরশা' => ['thana' => 'আকবরশাহ', 'district' => 'চট্টগ্রাম'],
        'akbarshah' => ['thana' => 'আকবরশাহ', 'district' => 'চট্টগ্রাম'],
        'akborsha' => ['thana' => 'আকবরশাহ', 'district' => 'চট্টগ্রাম'],
        'মিরসরাই' => ['thana' => 'মিরসরাই', 'district' => 'চট্টগ্রাম'],
        'সীতাকুণ্ড' => ['thana' => 'সীতাকুণ্ড', 'district' => 'চট্টগ্রাম'],
        'সীতাকুন্ড' => ['thana' => 'সীতাকুণ্ড', 'district' => 'চট্টগ্রাম'],
        'হাটহাজারী' => ['thana' => 'হাটহাজারী', 'district' => 'চট্টগ্রাম'],
        'রাউজান' => ['thana' => 'রাউজান', 'district' => 'চট্টগ্রাম'],
        'রাঙ্গুনিয়া' => ['thana' => 'রাঙ্গুনিয়া', 'district' => 'চট্টগ্রাম'],
        'পটিয়া' => ['thana' => 'পটিয়া', 'district' => 'চট্টগ্রাম'],
        'আনোয়ারা' => ['thana' => 'আনোয়ারা', 'district' => 'চট্টগ্রাম'],
        'বোয়ালখালী' => ['thana' => 'বোয়ালখালী', 'district' => 'চট্টগ্রাম'],
        'চন্দনাইশ' => ['thana' => 'চন্দনাইশ', 'district' => 'চট্টগ্রাম'],
        'সাতকানিয়া' => ['thana' => 'সাতকানিয়া', 'district' => 'চট্টগ্রাম'],
        'লোহাগাড়া' => ['thana' => 'লোহাগাড়া', 'district' => 'চট্টগ্রাম'],
        'বাঁশখালী' => ['thana' => 'বাঁশখালী', 'district' => 'চট্টগ্রাম'],
        'ফটিকছড়ি' => ['thana' => 'ফটিকছড়ি', 'district' => 'চট্টগ্রাম'],
        'সন্দ্বীপ' => ['thana' => 'সন্দ্বীপ', 'district' => 'চট্টগ্রাম'],
        'পাহাড়তলী' => ['thana' => 'পাহাড়তলী', 'district' => 'চট্টগ্রাম'],
        'হালিশহর' => ['thana' => 'হালিশহর', 'district' => 'চট্টগ্রাম'],
        'পতেঙ্গা' => ['thana' => 'পতেঙ্গা', 'district' => 'চট্টগ্রাম'],
        'বাকলিয়া' => ['thana' => 'বাকলিয়া', 'district' => 'চট্টগ্রাম'],
        'চান্দগাঁও' => ['thana' => 'চান্দগাঁও', 'district' => 'চট্টগ্রাম'],
        'পাঁচলাইশ' => ['thana' => 'পাঁচলাইশ', 'district' => 'চট্টগ্রাম'],
        'খুলশী' => ['thana' => 'খুলশী', 'district' => 'চট্টগ্রাম'],

        // Kishoreganj
        'করিমগঞ্জ' => ['thana' => 'করিমগঞ্জ', 'district' => 'কিশোরগঞ্জ'],
        'karimganj' => ['thana' => 'করিমগঞ্জ', 'district' => 'কিশোরগঞ্জ'],
        'ভৈরব' => ['thana' => 'ভৈরব', 'district' => 'কিশোরগঞ্জ'],
        'বাজিতপুর' => ['thana' => 'বাজিতপুর', 'district' => 'কিশোরগঞ্জ'],
        'কটিয়াদী' => ['thana' => 'কটিয়াদী', 'district' => 'কিশোরগঞ্জ'],
        'পাকুন্দিয়া' => ['thana' => 'পাকুন্দিয়া', 'district' => 'কিশোরগঞ্জ'],
        'হোসেনপুর' => ['thana' => 'হোসেনপুর', 'district' => 'কিশোরগঞ্জ'],
        'তাড়াইল' => ['thana' => 'তাড়াইল', 'district' => 'কিশোরগঞ্জ'],
        'ইটনা' => ['thana' => 'ইটনা', 'district' => 'কিশোরগঞ্জ'],
        'মিঠামইন' => ['thana' => 'মিঠামইন', 'district' => 'কিশোরগঞ্জ'],
        'অষ্টগ্রাম' => ['thana' => 'অষ্টগ্রাম', 'district' => 'কিশোরগঞ্জ'],
        'নিকলী' => ['thana' => 'নিকলী', 'district' => 'কিশোরগঞ্জ'],
        'কুলিয়ারচর' => ['thana' => 'কুলিয়ারচর', 'district' => 'কিশোরগঞ্জ'],

        // Noakhali
        'মাইজদী' => ['thana' => 'মাইজদী', 'district' => 'নোয়াখালী'],
        'মাইজদি' => ['thana' => 'মাইজদী', 'district' => 'নোয়াখালী'],
        'maijdee' => ['thana' => 'মাইজদী', 'district' => 'নোয়াখালী'],
        'বেগমগঞ্জ' => ['thana' => 'বেগমগঞ্জ', 'district' => 'নোয়াখালী'],
        'সোনাইমুড়ী' => ['thana' => 'সোনাইমুড়ী', 'district' => 'নোয়াখালী'],
        'চাটখিল' => ['thana' => 'চাটখিল', 'district' => 'নোয়াখালী'],
        'সেনবাগ' => ['thana' => 'সেনবাগ', 'district' => 'নোয়াখালী'],
        'হাতিয়া' => ['thana' => 'হাতিয়া', 'district' => 'নোয়াখালী'],
        'সুবর্ণচর' => ['thana' => 'সুবর্ণচর', 'district' => 'নোয়াখালী'],

        // Dhaka, Gazipur, Narayanganj
        'সাভার' => ['thana' => 'সাভার', 'district' => 'ঢাকা'],
        'savar' => ['thana' => 'সাভার', 'district' => 'ঢাকা'],
        'আশুলিয়া' => ['thana' => 'আশুলিয়া', 'district' => 'ঢাকা'],
        'ashulia' => ['thana' => 'আশুলিয়া', 'district' => 'ঢাকা'],
        'কেরানীগঞ্জ' => ['thana' => 'কেরানীগঞ্জ', 'district' => 'ঢাকা'],
        'ধামরাই' => ['thana' => 'ধামরাই', 'district' => 'ঢাকা'],
        'দোহার' => ['thana' => 'দোহার', 'district' => 'ঢাকা'],
        'টঙ্গী' => ['thana' => 'টঙ্গী', 'district' => 'গাজীপুর'],
        'টঙ্গি' => ['thana' => 'টঙ্গী', 'district' => 'গাজীপুর'],
        'tongi' => ['thana' => 'টঙ্গী', 'district' => 'গাজীপুর'],
        'কালিয়াকৈর' => ['thana' => 'কালিয়াকৈর', 'district' => 'গাজীপুর'],
        'কাপাসিয়া' => ['thana' => 'কাপাসিয়া', 'district' => 'গাজীপুর'],
        'শ্রীপুর' => ['thana' => 'শ্রীপুর', 'district' => 'গাজীপুর'],
        'রূপগঞ্জ' => ['thana' => 'রূপগঞ্জ', 'district' => 'নারায়ণগঞ্জ'],
        'সোনারগাঁও' => ['thana' => 'সোনারগাঁও', 'district' => 'নারায়ণগঞ্জ'],
        'আড়াইহাজার' => ['thana' => 'আড়াইহাজার', 'district' => 'নারায়ণগঞ্জ'],
        'সিদ্ধিরগঞ্জ' => ['thana' => 'সিদ্ধিরগঞ্জ', 'district' => 'নারায়ণগঞ্জ'],
        'ফতুল্লা' => ['thana' => 'ফতুল্লা', 'district' => 'নারায়ণগঞ্জ'],

        // Cumilla, Brahmanbaria, Chandpur, Feni, Cox's Bazar
        'দাউদকান্দি' => ['thana' => 'দাউদকান্দি', 'district' => 'কুমিল্লা'],
        'চান্দিনা' => ['thana' => 'চান্দিনা', 'district' => 'কুমিল্লা'],
        'দেবিদ্বার' => ['thana' => 'দেবিদ্বার', 'district' => 'কুমিল্লা'],
        'মুরাদনগর' => ['thana' => 'মুরাদনগর', 'district' => 'কুমিল্লা'],
        'বুড়িচং' => ['thana' => 'বুড়িচং', 'district' => 'কুমিল্লা'],
        'লাকসাম' => ['thana' => 'লাকসাম', 'district' => 'কুমিল্লা'],
        'চৌদ্দগ্রাম' => ['thana' => 'চৌদ্দগ্রাম', 'district' => 'কুমিল্লা'],
        'নাঙ্গলকোট' => ['thana' => 'নাঙ্গলকোট', 'district' => 'কুমিল্লা'],
        'হোমনা' => ['thana' => 'হোমনা', 'district' => 'কুমিল্লা'],
        'বরুড়া' => ['thana' => 'বরুড়া', 'district' => 'কুমিল্লা'],
        'আখাউড়া' => ['thana' => 'আখাউড়া', 'district' => 'ব্রাহ্মণবাড়িয়া'],
        'কসবা' => ['thana' => 'কসবা', 'district' => 'ব্রাহ্মণবাড়িয়া'],
        'নবীনগর' => ['thana' => 'নবীনগর', 'district' => 'ব্রাহ্মণবাড়িয়া'],
        'বাঞ্ছারামপুর' => ['thana' => 'বাঞ্ছারামপুর', 'district' => 'ব্রাহ্মণবাড়িয়া'],
        'সরাইল' => ['thana' => 'সরাইল', 'district' => 'ব্রাহ্মণবাড়িয়া'],
        'নাসিরনগর' => ['thana' => 'নাসিরনগর', 'district' => 'ব্রাহ্মণবাড়িয়া'],
        'আশুগঞ্জ' => ['thana' => 'আশুগঞ্জ', 'district' => 'ব্রাহ্মণবাড়িয়া'],
        'হাজীগঞ্জ' => ['thana' => 'হাজীগঞ্জ', 'district' => 'চাঁদপুর'],
        'মতলব' => ['thana' => 'মতলব', 'district' => 'চাঁদপুর'],
        'ফরিদগঞ্জ' => ['thana' => 'ফরিদগঞ্জ', 'district' => 'চাঁদপুর'],
        'শাহরাস্তি' => ['thana' => 'শাহরাস্তি', 'district' => 'চাঁদপুর'],
        'ছাগলনাইয়া' => ['thana' => 'ছাগলনাইয়া', 'district' => 'ফেনী'],
        'দাগনভূঞা' => ['thana' => 'দাগনভূঞা', 'district' => 'ফেনী'],
        'পরশুরাম' => ['thana' => 'পরশুরাম', 'district' => 'ফেনী'],
        'ফুলগাজী' => ['thana' => 'ফুলগাজী', 'district' => 'ফেনী'],
        'সোনাগাজী' => ['thana' => 'সোনাগাজী', 'district' => 'ফেনী'],
        'চকরিয়া' => ['thana' => 'চকরিয়া', 'district' => 'কক্সবাজার'],
        'টেকনাফ' => ['thana' => 'টেকনাফ', 'district' => 'কক্সবাজার'],
        'উখিয়া' => ['thana' => 'উখিয়া', 'district' => 'কক্সবাজার'],
        'রামু' => ['thana' => 'রামু', 'district' => 'কক্সবাজার'],
        'মহেশখালী' => ['thana' => 'মহেশখালী', 'district' => 'কক্সবাজার'],
        'কুতুবদিয়া' => ['thana' => 'কুতুবদিয়া', 'district' => 'কক্সবাজার'],
        'পেকুয়া' => ['thana' => 'পেকুয়া', 'district' => 'কক্সবাজার'],

        // Barishal division (Patuakhali, Bhola, Barguna)
        'কলাপাড়া' => ['thana' => 'কলাপাড়া', 'district' => 'পটুয়াখালী'],
        'কলাপাড়া' => ['thana' => 'কলাপাড়া', 'district' => 'পটুয়াখালী'],
        'গলাচিপা' => ['thana' => 'গলাচিপা', 'district' => 'পটুয়াখালী'],
        'বাউফল' => ['thana' => 'বাউফল', 'district' => 'পটুয়াখালী'],
        'দশমিনা' => ['thana' => 'দশমিনা', 'district' => 'পটুয়াখালী'],
        'মির্জাগঞ্জ' => ['thana' => 'মির্জাগঞ্জ', 'district' => 'পটুয়াখালী'],
        'দুমকি' => ['thana' => 'দুমকি', 'district' => 'পটুয়াখালী'],
        'রাঙ্গাবালী' => ['thana' => 'রাঙ্গাবালী', 'district' => 'পটুয়াখালী'],
        'চরফ্যাশন' => ['thana' => 'চরফ্যাশন', 'district' => 'ভোলা'],
        'লালমোহন' => ['thana' => 'লালমোহন', 'district' => 'ভোলা'],
        'বোরহানউদ্দিন' => ['thana' => 'বোরহানউদ্দিন', 'district' => 'ভোলা'],
        'তজুমদ্দিন' => ['thana' => 'তজুমদ্দিন', 'district' => 'ভোলা'],
        'দৌলতখান' => ['thana' => 'দৌলতখান', 'district' => 'ভোলা'],
        'মনপুরা' => ['thana' => 'মনপুরা', 'district' => 'ভোলা'],
        'পাথরঘাটা' => ['thana' => 'পাথরঘাটা', 'district' => 'বরগুনা'],
        'আমতলী' => ['thana' => 'আমতলী', 'district' => 'বরগুনা'],
        'বেতাগী' => ['thana' => 'বেতাগী', 'district' => 'বরগুনা'],
        'বামনা' => ['thana' => 'বামনা', 'district' => 'বরগুনা'],
        'তালতলী' => ['thana' => 'তালতলী', 'district' => 'বরগুনা'],

        // Mymensingh, Tangail, Sylhet, Rajshahi, Rangpur, Jashore, Satkhira
        'ত্রিশাল' => ['thana' => 'ত্রিশাল', 'district' => 'ময়মনসিংহ'],
        'ভালুকা' => ['thana' => 'ভালুকা', 'district' => 'ময়মনসিংহ'],
        'গফরগাঁও' => ['thana' => 'গফরগাঁও', 'district' => 'ময়মনসিংহ'],
        'মুক্তাগাছা' => ['thana' => 'মুক্তাগাছা', 'district' => 'ময়মনসিংহ'],
        'ফুলবাড়িয়া' => ['thana' => 'ফুলবাড়িয়া', 'district' => 'ময়মনসিংহ'],
        'ঈশ্বরগঞ্জ' => ['thana' => 'ঈশ্বরগঞ্জ', 'district' => 'ময়মনসিংহ'],
        'নান্দাইল' => ['thana' => 'নান্দাইল', 'district' => 'ময়মনসিংহ'],
        'গৌরীপুর' => ['thana' => 'গৌরীপুর', 'district' => 'ময়মনসিংহ'],
        'ফুলপুর' => ['thana' => 'ফুলপুর', 'district' => 'ময়মনসিংহ'],
        'হালুয়াঘাট' => ['thana' => 'হালুয়াঘাট', 'district' => 'ময়মনসিংহ'],
        'মির্জাপুর' => ['thana' => 'মির্জাপুর', 'district' => 'টাঙ্গাইল'],
        'সখীপুর' => ['thana' => 'সখীপুর', 'district' => 'টাঙ্গাইল'],
        'বাসাইল' => ['thana' => 'বাসাইল', 'district' => 'টাঙ্গাইল'],
        'কালিহাতী' => ['thana' => 'কালিহাতী', 'district' => 'টাঙ্গাইল'],
        'ঘাটাইল' => ['thana' => 'ঘাটাইল', 'district' => 'টাঙ্গাইল'],
        'মধুপুর' => ['thana' => 'মধুপুর', 'district' => 'টাঙ্গাইল'],
        'ধনবাড়ী' => ['thana' => 'ধনবাড়ী', 'district' => 'টাঙ্গাইল'],
        'গোপালপুর' => ['thana' => 'গোপালপুর', 'district' => 'টাঙ্গাইল'],
        'ভূঞাপুর' => ['thana' => 'ভূঞাপুর', 'district' => 'টাঙ্গাইল'],
        'নাগরপুর' => ['thana' => 'নাগরপুর', 'district' => 'টাঙ্গাইল'],
        'দেলদুয়ার' => ['thana' => 'দেলদুয়ার', 'district' => 'টাঙ্গাইল'],
        'গোলাপগঞ্জ' => ['thana' => 'গোলাপগঞ্জ', 'district' => 'সিলেট'],
        'শাহপরান' => ['thana' => 'শাহপরান', 'district' => 'সিলেট'],
        'শাহপরাণ' => ['thana' => 'শাহপরান', 'district' => 'সিলেট'],
        'shahporan' => ['thana' => 'শাহপরান', 'district' => 'সিলেট'],
        'shahparan' => ['thana' => 'শাহপরান', 'district' => 'সিলেট'],
        'জালালাবাদ' => ['thana' => 'জালালাবাদ', 'district' => 'সিলেট'],
        'মোগলাবাজার' => ['thana' => 'মোগলাবাজার', 'district' => 'সিলেট'],
        'দক্ষিণ সুরমা' => ['thana' => 'দক্ষিণ সুরমা', 'district' => 'সিলেট'],
        'বিয়ানীবাজার' => ['thana' => 'বিয়ানীবাজার', 'district' => 'সিলেট'],
        'জকিগঞ্জ' => ['thana' => 'জকিগঞ্জ', 'district' => 'সিলেট'],
        'কানাইঘাট' => ['thana' => 'কানাইঘাট', 'district' => 'সিলেট'],
        'জৈন্তাপুর' => ['thana' => 'জৈন্তাপুর', 'district' => 'সিলেট'],
        'গোয়াইনঘাট' => ['thana' => 'গোয়াইনঘাট', 'district' => 'সিলেট'],
        'ফেঞ্চুগঞ্জ' => ['thana' => 'ফেঞ্চুগঞ্জ', 'district' => 'সিলেট'],
        'বালাগঞ্জ' => ['thana' => 'বালাগঞ্জ', 'district' => 'সিলেট'],
        'বিশ্বনাথ' => ['thana' => 'বিশ্বনাথ', 'district' => 'সিলেট'],
        'ওসমানীনগর' => ['thana' => 'ওসমানীনগর', 'district' => 'সিলেট'],
        'শাহজাদপুর' => ['thana' => 'শাহজাদপুর', 'district' => 'সিরাজগঞ্জ'],
        'উল্লাপাড়া' => ['thana' => 'উল্লাপাড়া', 'district' => 'সিরাজগঞ্জ'],
        'বেলকুচি' => ['thana' => 'বেলকুচি', 'district' => 'সিরাজগঞ্জ'],
        'কাজিপুর' => ['thana' => 'কাজিপুর', 'district' => 'সিরাজগঞ্জ'],
        'রায়গঞ্জ' => ['thana' => 'রায়গঞ্জ', 'district' => 'সিরাজগঞ্জ'],
        'তাড়াশ' => ['thana' => 'তাড়াশ', 'district' => 'সিরাজগঞ্জ'],
        'ঈশ্বরদী' => ['thana' => 'ঈশ্বরদী', 'district' => 'পাবনা'],
        'সাঁথিয়া' => ['thana' => 'সাঁথিয়া', 'district' => 'পাবনা'],
        'বেড়া' => ['thana' => 'বেড়া', 'district' => 'পাবনা'],
        'সুজানগর' => ['thana' => 'সুজানগর', 'district' => 'পাবনা'],
        'চাটমোহর' => ['thana' => 'চাটমোহর', 'district' => 'পাবনা'],
        'শাজাহানপুর' => ['thana' => 'শাজাহানপুর', 'district' => 'বগুড়া'],
        'শিবগঞ্জ' => ['thana' => 'শিবগঞ্জ', 'district' => 'বগুড়া'],
        'সোনাতলা' => ['thana' => 'সোনাতলা', 'district' => 'বগুড়া'],
        'গাবতলী' => ['thana' => 'গাবতলী', 'district' => 'বগুড়া'],
        'সারিয়াকান্দি' => ['thana' => 'সারিয়াকান্দি', 'district' => 'বগুড়া'],
        'ধুনট' => ['thana' => 'ধুনট', 'district' => 'বগুড়া'],
        'আদমদীঘি' => ['thana' => 'আদমদীঘি', 'district' => 'বগুড়া'],
        'দুপচাঁচিয়া' => ['thana' => 'দুপচাঁচিয়া', 'district' => 'বগুড়া'],
        'বেনাপোল' => ['thana' => 'বেনাপোল', 'district' => 'যশোর'],
        'শার্শা' => ['thana' => 'শার্শা', 'district' => 'যশোর'],
        'ঝিকরগাছা' => ['thana' => 'ঝিকরগাছা', 'district' => 'যশোর'],
        'চৌগাছা' => ['thana' => 'চৌগাছা', 'district' => 'যশোর'],
        'মণিরামপুর' => ['thana' => 'মণিরামপুর', 'district' => 'যশোর'],
        'কেশবপুর' => ['thana' => 'কেশবপুর', 'district' => 'যশোর'],
        'অভয়নগর' => ['thana' => 'অভয়নগর', 'district' => 'যশোর'],
        'শ্যামনগর' => ['thana' => 'শ্যামনগর', 'district' => 'সাতক্ষীরা'],
        'আশাশুনি' => ['thana' => 'আশাশুনি', 'district' => 'সাতক্ষীরা'],
        'দেবহাটা' => ['thana' => 'দেবহাটা', 'district' => 'সাতক্ষীরা'],
        'কলারোয়া' => ['thana' => 'কলারোয়া', 'district' => 'সাতক্ষীরা'],
        'সৈয়দপুর' => ['thana' => 'সৈয়দপুর', 'district' => 'নীলফামারী'],
        'ডোমার' => ['thana' => 'ডোমার', 'district' => 'নীলফামারী'],
        'ডিমলা' => ['thana' => 'ডিমলা', 'district' => 'নীলফামারী'],
        'জলঢাকা' => ['thana' => 'জলঢাকা', 'district' => 'নীলফামারী'],
        'বিরামপুর' => ['thana' => 'বিরামপুর', 'district' => 'দিনাজপুর'],
        'পার্বতীপুর' => ['thana' => 'পার্বতীপুর', 'district' => 'দিনাজপুর'],
        'ফুলবাড়ী' => ['thana' => 'ফুলবাড়ী', 'district' => 'দিনাজপুর'],
        'বীরগঞ্জ' => ['thana' => 'বীরগঞ্জ', 'district' => 'দিনাজপুর'],
        'হাকিমপুর' => ['thana' => 'হাকিমপুর', 'district' => 'দিনাজপুর'],
        'ঘোড়াঘাট' => ['thana' => 'ঘোড়াঘাট', 'district' => 'দিনাজপুর'],
        'চিরিরবন্দর' => ['thana' => 'চিরিরবন্দর', 'district' => 'দিনাজপুর'],
        'মিঠাপুকুর' => ['thana' => 'মিঠাপুকুর', 'district' => 'রংপুর'],
        'বদরগঞ্জ' => ['thana' => 'বদরগঞ্জ', 'district' => 'রংপুর'],
        'তারাগঞ্জ' => ['thana' => 'তারাগঞ্জ', 'district' => 'রংপুর'],
        'গঙ্গাচড়া' => ['thana' => 'গঙ্গাচড়া', 'district' => 'রংপুর'],
        'কাউনিয়া' => ['thana' => 'কাউনিয়া', 'district' => 'রংপুর'],
        'পীরগাছা' => ['thana' => 'পীরগাছা', 'district' => 'রংপুর'],
        'বাঘা' => ['thana' => 'বাঘা', 'district' => 'রাজশাহী'],
        'চারঘাট' => ['thana' => 'চারঘাট', 'district' => 'রাজশাহী'],
        'পুঠিয়া' => ['thana' => 'পুঠিয়া', 'district' => 'রাজশাহী'],
        'বাগমারা' => ['thana' => 'বাগমারা', 'district' => 'রাজশাহী'],
        'তানোর' => ['thana' => 'তানোর', 'district' => 'রাজশাহী'],
        'গোদাগাড়ী' => ['thana' => 'গোদাগাড়ী', 'district' => 'রাজশাহী'],
    ];

    /** Well-known Dhaka/metro areas that count as both area & thana when paired with urban street details (house/road/sector/block). */
    private const URBAN_AREAS = [
        'মিরপুর', 'উত্তরা', 'ধানমন্ডি', 'গুলশান', 'বনানী', 'মোহাম্মদপুর', 'বাড্ডা', 'রামপুরা', 'খিলগাঁও',
        'যাত্রাবাড়ী', 'যাত্রাবাড়ি', 'সাভার', 'আশুলিয়া', 'কেরানীগঞ্জ', 'টঙ্গী', 'টঙ্গি', 'মতিঝিল',
        'ফার্মগেট', 'শাহবাগ', 'পল্টন', 'কলাবাগান', 'লালবাগ', 'হাজারীবাগ', 'কামরাঙ্গীরচর', 'ডেমরা',
        'খিলক্ষেত', 'বসুন্ধরা', 'আফতাবনগর', 'বনশ্রী', 'শ্যামলী', 'কল্যাণপুর', 'আগারগাঁও', 'কাফরুল',
        'তেজগাঁও', 'মহাখালী', 'ওয়ারী', 'সুত্রাপুর', 'কোতোয়ালী', 'কোতোয়ালি', 'চকবাজার', 'আকবরশাহ',
        'আকবরশা', 'পাহাড়তলী', 'হালিশহর', 'পতেঙ্গা', 'আগ্রাবাদ', 'নাসিরাবাদ', 'খুলশী', 'পাঁচলাইশ',
        'mirpur', 'uttara', 'dhanmondi', 'gulshan', 'banani', 'mohammadpur', 'badda', 'rampura',
        'khilgaon', 'jatrabari', 'savar', 'ashulia', 'tongi', 'motijheel', 'bashundhara', 'banasree',
        'shyamoli', 'mohakhali', 'tejgaon', 'wari', 'kotwali', 'chawkbazar', 'agrabad', 'halishahar',
    ];

    /**
     * Extract an 11-digit BD mobile phone number from text, handling Bangla digits
     * (০-৯), dashes ("01752-699777"), and spaced digits ("০১৯ ০৪ ৯ ১১ ৪১০").
     */
    public function extractPhone(string $text): ?string
    {
        return $this->extractAllPhones($text)['phone'];
    }

    /**
     * Extract primary and optional alternative 11-digit BD mobile numbers from text.
     *
     * @return array{phone: ?string, alt_phone: ?string}
     */
    public function extractAllPhones(string $text): array
    {
        $norm = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $found = [];
        if (preg_match_all('/(?<!\d)(?:\+?88)?\s*(0\s*1\s*[3-9](?:[\s\-]*\d){8})(?!\d)/u', $norm, $ms)) {
            foreach ($ms[1] as $raw) {
                $digits = preg_replace('/\D+/', '', $raw) ?? '';
                if (preg_match('/^01[3-9]\d{8}$/', $digits) && ! in_array($digits, $found, true)) {
                    $found[] = $digits;
                }
            }
        }

        return [
            'phone' => $found[0] ?? null,
            'alt_phone' => $found[1] ?? null,
        ];
    }

    /** Extract Post Office / ডাকঘর / পোস্ট অফিস from text. */
    public function extractPostOffice(string $text): ?string
    {
        if (preg_match('/(?:পোস্ট\s*অফিস|পোস্ট|ডাকঘর|ডাক|post\s*office|p\.?\s*o\.?)\s*[:：\-]?\s*([^\n,;।]{2,35})/iu', $text, $m)) {
            $raw = (string) preg_replace('/\s*(?:ইউনিয়ন|ইউনিয়ন|থানা|তানা|উপজেলা|জেলা|জীলা|ফোন|মোবাইল|union|thana|upazila|district|01\d|০১[০-৯]).*$/iu', '', trim($m[1]));

            return $this->cleanPart($raw);
        }

        return null;
    }

    /** Extract Union / ইউনিয়ন from text. */
    public function extractUnion(string $text): ?string
    {
        if (preg_match('/(?:ইউনিয়ন|ইউনিয়ন|\bunion\b)\s*[:：\-]?\s*([^\n,;।]{2,35})/iu', $text, $m)) {
            $raw = (string) preg_replace('/\s*(?:পোস্ট|ডাকঘর|থানা|তানা|উপজেলা|জেলা|জীলা|ফোন|মোবাইল|post|thana|upazila|district|01\d|০১[০-৯]).*$/iu', '', trim($m[1]));

            return $this->cleanPart($raw);
        }

        return null;
    }

    /**
     * Convert canonical Bangla district name to English (for orders.district consistency).
     */
    public function districtToEnglish(?string $banglaDistrict): ?string
    {
        if ($banglaDistrict === null || trim($banglaDistrict) === '') {
            return null;
        }
        $clean = trim($banglaDistrict);
        if (isset(self::DISTRICT_EN_MAP[$clean])) {
            return self::DISTRICT_EN_MAP[$clean];
        }
        $matched = $this->matchDistrictName($clean);

        return $matched !== null ? (self::DISTRICT_EN_MAP[$matched] ?? $matched) : null;
    }

    /**
     * Detect synthetic/auto-generated social usernames or non-name display handles
     * (e.g. "user1482232415156", "suraf000", "md248979", ".1414526",
     * ".mohammad.rasool.a", "আর কোন ডিজাইন আছে", "রুবেল থানা মঠবাড়িয়া জেলা পিরিজপুর")
     * that are NOT a clean customer real name.
     */
    public function isSyntheticName(?string $name): bool
    {
        $n = trim((string) ($name ?? ''));
        if ($n === '' || mb_strlen($n) < 2) {
            return true;
        }
        $low = mb_strtolower($n);
        if (in_array($low, ['tiktok user', 'messenger user', 'facebook user', 'instagram user', 'whatsapp user', 'customer', 'guest', 'user', 'unknown'], true)) {
            return true;
        }
        if (str_starts_with($low, 'user') && preg_match('/\d{4,}/', $low)) {
            return true;
        }
        // Starts or ends with dot/underscore/at-sign (e.g. ".mohammad.rasool.a", ".1414526")
        if (preg_match('/^[._@]|[._@]$/', $n)) {
            return true;
        }
        // Pure digits/dots/symbols
        if (preg_match('/^[\d._\-@+\s]+$/', $n)) {
            return true;
        }
        // Any digit inside a single-word handle ("suraf000", "md248979", "trdhjju5478", "shanti60287", "roni.mie4", "01879666198...1")
        if (! str_contains($n, ' ') && preg_match('/\d/', $n)) {
            return true;
        }
        // Contains dots/underscores with no spaces (social handle like "md.melon", "hdh.dhhf")
        if (! str_contains($n, ' ') && preg_match('/[._]/', $n)) {
            return true;
        }
        // Contains address keywords, shopping/chat verbs, or photo/price words as WHOLE words
        // (avoids false positives on real Bangladeshi surnames like "মোঃ সোহেল পাঠান" or "পিকলু")
        $hasHonorific = (bool) preg_match('/^(?:মোঃ|মো:|মো\.|মোহাম্মদ|মোসাঃ|মোসা:|মোসাম্মৎ|শ্রী|md\.?|mst\.?|mohammad|muhammad)/iu', $n);
        if (preg_match('/(?<![\p{L}])(?:থানা|জেলা|গ্রাম|উপজেলা|ডিজাইন|কালার|দাম|কত|অর্ডার|আছে|চাই|প্রাইস|দেকি|দেখি|দেখব|দেখাও|দেখান|কাপর|কাপড়|ঘুলা|গুলো|গুলা|পিক|ছবি|দাও|দেন|পাঠাও|টাকা|থ্রিপিস|জামা|ড্রেস|লাগবে|নিব|নেব|কোথায়|কই|দোকান|স্ক্রিনশট|ডেলিভারি|ভালো|কেমন|thana|district|design|price|pic|photo|cloth)(?![\p{L}])/iu', $n)) {
            return true;
        }
        // Only reject standalone "পাঠান" (verb "send") when NOT part of a multi-word personal name (e.g. "মোঃ সোহেল পাঠান")
        $words = preg_split('/\s+/u', $n) ?: [];
        if (count($words) === 1 && preg_match('/^পাঠান$/u', $n)) {
            return true;
        }
        // Sentences with 5+ words (without an honorific prefix) are chat fragments, never personal names
        if (count($words) > 4 && ! $hasHonorific) {
            return true;
        }

        return false;
    }

    /**
     * Extract a real customer name from explicit patterns like "আমার নাম রুবেল থানা..."
     * without letting address labels bleed into the name.
     */
    public function extractRealName(string $text): ?string
    {
        // Strip location/entity "X-এর নাম ..." phrases FIRST so "গ্রামের নাম পরগনা ফলিত"
        // or "থানার নাম শাহপরান" NEVER gets misread as the customer's personal name!
        $nameWork = (string) preg_replace(
            '/(?:গ্রামের|গ্রাম|থানার|উপজেলার|জেলার|এলাকার|মহল্লার|পাড়ার|বাজারের|ডাকঘরের|পোস্টের|পোস্ট\s+অফিসের|ইউনিয়নের|দোকানের|পণ্যের|প্রোডাক্টের|রোডের)\s+নাম\s*[:：\-]?\s*[^\n,;।]*/iu',
            ' ',
            $text
        );

        if (preg_match('/(?:আমার\s+নাম|নাম|amar\s+nam|amr\s+nam|my\s+name(?:\s+is)?|\bname\b)\s*[:：\-]?\s*([^\n,;।]{2,40})/iu', $nameWork, $m)) {
            $raw = trim($m[1]);
            // Stop right before any address/phone label or known district/thana
            $raw = (string) preg_replace('/\s*(?:গ্রাম|গাম|এলাকা|বাসা|থানা|তানা|উপজেলা|জেলা|জীলা|ফোন|মোবাইল|নাম্বার|নম্বর|পোস্ট|ডাকঘর|village|thana|upazila|district|phone|mobile|01\d|০১[০-৯]).*$/iu', '', $raw);
            $clean = $this->cleanPart($raw);
            if ($clean !== null && mb_strlen($clean) >= 2 && mb_strlen($clean) <= 35 && ! $this->isSyntheticName($clean) && ! $this->isLocationToken($clean)) {
                return $clean;
            }
        }
        // Unlabelled honorific personal name on its own line (e.g. "মোঃ রনি মিয়া", "মো:শেখ ফরিদ", "Md. Karim")
        if (preg_match('/(?:^|\n)\s*((?:মোঃ|মো:|মো\.|মোহাম্মদ|মোসাঃ|মোসা:|মোসাম্মৎ|শ্রী|md\.?|mst\.?|mohammad|muhammad)\s*[^\n,;।\/]{2,32})/iu', $nameWork, $m)) {
            $raw = trim($m[1]);
            $raw = (string) preg_replace('/\s*(?:গ্রাম|গাম|এলাকা|বাসা|থানা|তানা|উপজেলা|জেলা|জীলা|ফোন|মোবাইল|নাম্বার|নম্বর|01\d|০১[০-৯]).*$/iu', '', $raw);
            $clean = $this->cleanPart($raw);
            if ($clean !== null && mb_strlen($clean) >= 3 && mb_strlen($clean) <= 35 && ! $this->isSyntheticName($clean) && ! $this->isLocationToken($clean)) {
                return $clean;
            }
        }
        // "আমার <Name> থানা/জেলা..." (missing word "নাম", e.g. "আমার রুবেল থানা মঠবাড়িয়া জেলা পিরিজপুর")
        if (preg_match('/আমার\s+([^\s,;।\n]{2,20})\s+(?:থানা|তানা|উপজেলা|জেলা|গ্রাম)/iu', $nameWork, $m)) {
            $cand = $this->cleanPart($m[1]);
            $skip = ['নাম', 'বাসা', 'বাড়ি', 'ঠিকানা', 'গ্রাম', 'থানা', 'জেলা', 'ফোন', 'মোবাইল', 'এলাকা'];
            if ($cand !== null && ! in_array($cand, $skip, true) && ! $this->isSyntheticName($cand) && ! $this->isLocationToken($cand)) {
                return $cand;
            }
        }

        // Unlabelled name immediately preceding a comma/newline + BD mobile number
        // e.g. "তানভীর আহমেদ, 01712345678, মিরপুর ১০, ঢাকা" or "সুমাইয়া আক্তার\n018..."
        // Note: include \p{M} so Bengali vowel signs (া, ী, ে, ু, etc.) match cleanly!
        $normPhoneCheck = strtr($nameWork, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        if (preg_match('/(?:^|\n)\s*([\p{L}\p{M}\.\s]{3,35}?)\s*[,\n]\s*(?:\+?88)?01[3-9]\d{8}\b/u', $normPhoneCheck, $m)) {
            $clean = $this->cleanPart($m[1]);
            $wCnt = $clean !== null ? count(preg_split('/\s+/u', $clean) ?: []) : 0;
            if ($clean !== null && $wCnt >= 1 && $wCnt <= 4 && ! $this->isSyntheticName($clean) && ! $this->isLocationToken($clean)) {
                return $clean;
            }
        }

        return null;
    }

    /**
     * True ONLY if the candidate string itself IS a District or Thana name (never reject
     * real multi-word Bangladeshi personal names like "মোঃ পলাশ", "পলাশ আহমেদ", or "বিশ্বনাথ রায়"!).
     */
    public function isLocationToken(string $candidate): bool
    {
        $c = trim($candidate);
        if ($c === '') {
            return false;
        }
        // Personal honorific prefix always indicates a person, not a district/thana
        if (preg_match('/^(?:মোঃ|মো:|মো\.|মোহাম্মদ|মোসাঃ|মোসা:|মোসাম্মৎ|শ্রী|মিসেস|মিস|md\.?|mst\.?|mr\.?|mrs\.?|ms\.?)\s+/iu', $c)) {
            return false;
        }
        $words = preg_split('/\s+/u', $c) ?: [];
        // Multi-word strings (2+ words) are only location tokens if the WHOLE string matches a district/thana,
        // not merely because one word happens to share a name with a thana (e.g. "পলাশ আহমেদ").
        if (count($words) >= 2) {
            $lower = mb_strtolower($c, 'UTF-8');
            $matchedDist = $this->matchDistrictName($c);
            if ($matchedDist !== null && mb_strtolower($matchedDist, 'UTF-8') === $lower) {
                return true;
            }
            $matchedThana = $this->matchKnownThana($c);
            if ($matchedThana !== null && mb_strtolower((string) ($matchedThana['thana'] ?? ''), 'UTF-8') === $lower) {
                return true;
            }

            return false;
        }

        return $this->matchDistrictName($c) !== null || $this->matchKnownThana($c) !== null;
    }

    /**
     * Parse village/area, thana/upazila, and district from free-form customer text
     * and merge with any previously captured parts on the conversation.
     *
     * @param  array{village?: ?string, thana?: ?string, district?: ?string}  $existing
     * @return array{village: ?string, thana: ?string, district: ?string, changed: bool, urban_complete: bool, ambiguous: bool}
     */
    public function parseAndMerge(string $text, array $existing = [], ?string $phone = null, ?string $statedName = null): array
    {
        $prev = [
            'village' => $this->cleanPart($existing['village'] ?? null),
            'thana' => $this->cleanPart($existing['thana'] ?? null),
            'district' => $this->cleanPart($existing['district'] ?? null),
        ];

        $work = $text;
        $extractedPhone = $phone ?: $this->extractPhone($text);
        if ($extractedPhone !== null && $extractedPhone !== '') {
            $work = str_replace($extractedPhone, ' ', $work);
        }
        // Strip normalized/Bangla/spaced mobile numbers & +880 forms from working address text
        $work = (string) preg_replace('/(?:\+?88)?\s*0\s*1\s*[3-9](?:[\s\-]*\d){8}/u', ' ', $work);
        $work = (string) preg_replace('/(?:\+?৮৮)?\s*০\s*১\s*[৩-৯](?:[\s\-]*[০-৯]){8}/u', ' ', $work);
        if ($statedName !== null && $statedName !== '') {
            $work = str_replace($statedName, ' ', $work);
        }

        // Normalize location-name phrases ("গ্রামের নাম পরগনা ফলিত" -> "গ্রাম: পরগনা ফলিত")
        // BEFORE stripping personal "নাম ..." so village/thana/district values are NEVER erased!
        $work = (string) preg_replace('/(?:গ্রামের|গ্রাম)\s+নাম\s*[:：\-]?/iu', 'গ্রাম: ', $work);
        $work = (string) preg_replace('/(?:এলাকার|মহল্লার|পাড়ার|বাজারের)\s+নাম\s*[:：\-]?/iu', 'এলাকা: ', $work);
        $work = (string) preg_replace('/(?:থানার|উপজেলার)\s+নাম\s*[:：\-]?/iu', 'থানা: ', $work);
        $work = (string) preg_replace('/(?:জেলার)\s+নাম\s*[:：\-]?/iu', 'জেলা: ', $work);
        $work = (string) preg_replace('/(?:ডাকঘরের|পোস্টের|পোস্ট\s+অফিসের)\s+নাম\s*[:：\-]?/iu', 'পোস্ট: ', $work);

        // Remove ONLY the personal name value up to the next address label (so "আমার নাম রুবেল থানা মঠবাড়িয়া জেলা পিরিজপুর" keeps "থানা মঠবাড়িয়া জেলা পিরিজপুর"!)
        $work = (string) preg_replace('/(?:আমার\s+নাম|নাম|amar\s+nam|amr\s+nam|my\s+name(?:\s+is)?|\bname\b)\s*[:：\-]?\s*[^\n,;।]*?(?=(?:গ্রাম|গাম|এলাকা|বাসা|থানা|তানা|উপজেলা|জেলা|জীলা|পোস্ট|ডাকঘর|village|thana|upazila|district|\n|,|;|।|$))/iu', ' ', $work);
        $work = (string) preg_replace('/(?:ফোন\s*নম্বর|ফোন\s*নাম্বার|মোবাইল\s*নম্বর|মোবাইল\s*নাম্বার|ফোন|মোবাইল|নাম্বার|নম্বর|\bphone\b|\bmobile\b|\bnumber\b)\s*[:：\-]?/iu', ' ', $work);

        $hasExplicitLocLabel = (bool) preg_match('/(?:থানা|তানা|উপজেলা|জেলা|জীলা|thana|upazila|district)/iu', $work);
        $district = $this->extractDistrict($work);
        $thanaInfo = $this->extractThanaWithDistrict($work, $district);
        $thana = $thanaInfo['thana'];
        // If we ALREADY captured thana + district and the customer sent an unlabelled village/bazar
        // (e.g. "মির্জাপুর বাজার" after "বগুড়া, শেরপুর"), NEVER let a bazar name overwrite their thana/district!
        if (! $hasExplicitLocLabel && $prev['thana'] !== null && $prev['district'] !== null && $prev['village'] === null) {
            $thana = null;
            $district = null;
            $village = $this->cleanPart($work);
        } else {
            if ($district === null && $thanaInfo['district'] !== null) {
                $district = $thanaInfo['district'];
            }
            $village = $this->extractVillage($work, $district, $thana);
        }

        // Multi-line rural address rescue: e.g.
        //   "গ্রাম বথুয়াদি নারকিজ টেলিকম \n মাথবদী \n নরসিংদী"
        // If we have village + district, and thana is still null, check any remaining
        // standalone line/segment between them instead of dropping it!
        if ($thana === null && ($village !== null || $district !== null)) {
            $leftoverLines = $this->splitSegments($work);
            foreach ($leftoverLines as $seg) {
                $segClean = $this->cleanPart($seg);
                if ($segClean === null || mb_strlen($segClean) < 2 || mb_strlen($segClean) > 30) {
                    continue;
                }
                if ($village !== null && (str_contains($village, $segClean) || str_contains($segClean, $village))) {
                    continue;
                }
                if ($district !== null && $this->matchDistrictName($segClean) === $district) {
                    continue;
                }
                if ($this->looksLikeNonAddressChatter($segClean)) {
                    continue;
                }
                if (preg_match('/^(?:মোঃ|মো:|মো\.|মোহাম্মদ|মোসাঃ|md\.?|mst\.?)\s+/iu', $segClean)) {
                    continue;
                }
                $words = preg_split('/\s+/u', $segClean) ?: [];
                if (count($words) <= 2 && $village !== null && $district !== null) {
                    $thana = $segClean;
                    break;
                }
            }
        }

        // If customer sent a short single-part reply (e.g. just "পাথরঘাটা" or "সদর" or "মির্জাপুর বাজার")
        // while we already have other parts, infer what part it fills if nothing was labelled!
        $cleanBare = $this->cleanPart($work);
        $looksLikePersonName = $cleanBare !== null
            && (bool) preg_match('/^(?:মোঃ|মো:|মো\.|মোহাম্মদ|মোসাঃ|মোসা:|মোসাম্মৎ|শ্রী|md\.?|mst\.?|mohammad|muhammad|mr\.?|mrs\.?)\s+/iu', $cleanBare);
        if ($cleanBare !== null && ! $looksLikePersonName && mb_strlen($cleanBare) >= 2 && mb_strlen($cleanBare) <= 80 && ! $this->looksLikeNonAddressChatter($cleanBare)) {
            if ($district === null && $thana === null && $village === null) {
                if ($prev['district'] !== null && $prev['thana'] !== null && $prev['village'] === null) {
                    $village = $cleanBare;
                } elseif ($prev['district'] !== null && $prev['thana'] === null && $prev['village'] !== null) {
                    $thana = $cleanBare;
                } elseif ($prev['district'] !== null && $prev['thana'] === null && $prev['village'] === null) {
                    $segs = $this->splitSegments($cleanBare);
                    if (count($segs) >= 2) {
                        $village = $segs[0];
                        $thana = $segs[1];
                    }
                }
            } elseif ($district !== null && $thana === null && $village === null) {
                $leftover = $this->stripMatchedDistrict($work, $district);
                $segs = $this->splitSegments($leftover);
                if (count($segs) >= 2) {
                    $village = $segs[0];
                    $thana = $segs[1];
                } elseif (count($segs) === 1 && $segs[0] !== '') {
                    $tokens = preg_split('/\s+/u', $segs[0]) ?: [];
                    if (count($tokens) >= 3) {
                        $thana = $tokens[0];
                        $village = implode(' ', array_slice($tokens, 1));
                    } elseif (count($tokens) === 2) {
                        $thana = $tokens[0];
                        $village = $tokens[1];
                    } else {
                        if ($prev['thana'] === null) {
                            $thana = $segs[0];
                        } elseif ($prev['village'] === null) {
                            $village = $segs[0];
                        }
                    }
                }
            } elseif ($thana !== null && $village === null) {
                $leftover = $this->stripMatchedThanaAndDistrict($work, $thana, $district);
                if ($leftover !== null && mb_strlen($leftover) >= 3 && ! $this->looksLikeNonAddressChatter($leftover)) {
                    $village = $leftover;
                }
            }
        }

        // Check if this is a complete urban street address (e.g. "House 12, Road 4, Mirpur, Dhaka")
        $urbanComplete = $this->isCompleteUrbanAddress($text, $district ?? $prev['district']);
        if ($urbanComplete) {
            $district = $district ?? $prev['district'] ?? $this->extractDistrict($text);
            if ($thana === null && $prev['thana'] === null) {
                $thana = $this->extractUrbanArea($text);
            }
            if ($village === null && $prev['village'] === null) {
                $village = $this->cleanPart($work);
            }
        }

        $postOffice = $this->extractPostOffice($text);
        $union = $this->extractUnion($text);
        $merged = [
            'village' => $village ?? $prev['village'],
            'post_office' => $postOffice ?? $this->cleanPart($existing['post_office'] ?? null),
            'union' => $union ?? $this->cleanPart($existing['union'] ?? null),
            'thana' => $thana ?? $prev['thana'],
            'district' => $district ?? $prev['district'],
        ];
        $ambiguous = $this->isAmbiguousAddress($text, $merged);
        if ($ambiguous) {
            // Do NOT pollute clean village with garbled placeholder text like "গ্রামের নাম বল" or bare "বাসা <thana>"
            $vCur = $merged['village'];
            $thCur = $merged['thana'];
            $vBare = $vCur !== null ? trim((string) preg_replace('/^(?:বাসা|গ্রাম|এলাকা|বাড়ি|বাড়ী)\s*[:：\-]?\s*/iu', '', $vCur)) : '';
            if ($vCur !== null && (preg_match('/গ্রামের\s*নাম|ঠিকানা|জেলা|থানা|ফোন/iu', $vCur) || ($thCur !== null && mb_strtolower($vBare) === mb_strtolower($thCur)))) {
                $merged['village'] = $prev['village'];
            }
        }
        $prevFull = [
            'village' => $prev['village'],
            'post_office' => $this->cleanPart($existing['post_office'] ?? null),
            'union' => $this->cleanPart($existing['union'] ?? null),
            'thana' => $prev['thana'],
            'district' => $prev['district'],
        ];
        $changed = $merged !== $prevFull;

        return [
            'village' => $merged['village'],
            'post_office' => $merged['post_office'],
            'union' => $merged['union'],
            'thana' => $merged['thana'],
            'district' => $merged['district'],
            'changed' => $changed,
            'urban_complete' => $urbanComplete && ! $ambiguous,
            'ambiguous' => $ambiguous,
        ];
    }

    /**
     * Detect messy/garbled addresses where the AI must clarify separately instead of
     * building an order card (e.g. "আলামিন গাজী খরা জেলা কয়রা থানা গ্রামের নাম বল...").
     *
     * @param  array{village?: ?string, thana?: ?string, district?: ?string}  $parts
     */
    public function isAmbiguousAddress(string $rawText, array $parts = []): bool
    {
        $t = trim($rawText);
        if ($t === '') {
            return false;
        }
        // Truncated/incomplete village label like "গ্রামের নাম বল" or "গ্রামের নাম ..." with <= 3 chars after
        if (preg_match('/গ্রামের\s*নাম\s*(?:বল|ব|কি|কী)?\s*(?:ফোন|মোবাইল|$|\d|০)/iu', $t)) {
            return true;
        }
        // Labelled "<word> জেলা" (on the SAME line!) where <word> is NOT a real Bangladesh district
        // AND no valid district follows the word "জেলা" (e.g. "খরা জেলা কয়রা থানা" -> ambiguous,
        // whereas "থানা মঠবাড়িয়া জেলা পিরিজপুর" or "থানা তারাকান্দ \n জেলা ময়মনসিংহ" is completely valid!).
        if (preg_match('/([^\s,;।\n]{2,20})[ \t]+জেলা(?![ \t]*[:：\-]?[ \t]*(?:[^\s,;।\n]+))/iu', $t, $m)) {
            $before = trim($m[1]);
            $ignoreWords = ['আমার', 'আপনার', 'নিজ', 'কোন', 'থানা', 'উপজেলা', 'গ্রাম', 'এলাকা', 'নাম', 'ও', 'আর', 'এবং'];
            if (! in_array($before, $ignoreWords, true) && $this->matchDistrictName($before) === null && $this->matchKnownThana($before) === null) {
                return true;
            }
        }
        // Also catch "<fakeWord> জেলা <thana> থানা" where NO real district follows "জেলা" (e.g. "আলামিন গাজী খরা জেলা কয়রা থানা")
        if (preg_match('/([^\s,;।\n]{2,20})[ \t]+জেলা[ \t]+([^\s,;।\n]{2,20})[ \t]+থানা/iu', $t, $m)) {
            $before = trim($m[1]);
            if ($this->matchDistrictName($before) === null && $this->matchKnownThana($before) === null) {
                return true;
            }
        }
        // Village looks identical to thana (or just "বাসা/গ্রাম <thana>" with no actual village/road/house number!)
        $v = $this->cleanPart($parts['village'] ?? null);
        $th = $this->cleanPart($parts['thana'] ?? null);
        if ($v !== null && $th !== null && ! $this->isCompleteUrbanAddress($t, $parts['district'] ?? null)) {
            $vBare = trim((string) preg_replace('/^(?:বাসা|গ্রাম|এলাকা|বাড়ি|বাড়ী)\s*[:：\-]?\s*/iu', '', $v));
            if (mb_strtolower($v) === mb_strtolower($th) || mb_strtolower($vBare) === mb_strtolower($th)) {
                return true;
            }
        }
        if ($v !== null && preg_match('/^বাসা\s+[^\s]+\s+(?:আল\s+আমিন|আলামিন|গাজী|মোঃ)/iu', $v)) {
            return true;
        }

        return false;
    }

    /**
     * Return which of ['village', 'thana', 'district'] are still missing.
     *
     * @param  array{village?: ?string, thana?: ?string, district?: ?string}  $parts
     * @return list<string>
     */
    public function missingAddressParts(array $parts, ?string $rawAddress = null): array
    {
        if ($rawAddress !== null && $rawAddress !== '' && $this->isCompleteUrbanAddress($rawAddress, $parts['district'] ?? null) && ! $this->isAmbiguousAddress($rawAddress, $parts)) {
            return [];
        }

        $missing = [];
        if ($this->cleanPart($parts['village'] ?? null) === null) {
            $missing[] = 'village';
        }
        if ($this->cleanPart($parts['thana'] ?? null) === null) {
            $missing[] = 'thana';
        }
        if ($this->cleanPart($parts['district'] ?? null) === null) {
            $missing[] = 'district';
        }

        return $missing;
    }

    /**
     * Format a clean combined delivery address from parsed parts.
     *
     * @param  array{village?: ?string, thana?: ?string, district?: ?string}  $parts
     */
    public function formatAddress(array $parts): string
    {
        $pieces = [];
        if (($v = $this->cleanPart($parts['village'] ?? null)) !== null) {
            $pieces[] = preg_match('/গ্রাম|বাসা|রোড|হোল্ডিং|বাজার|পাড়া|এলাকা|সেক্টর|ব্লক|কলোনি|মার্কেট|house|road|village|bazar/iu', $v)
                ? $v
                : 'গ্রাম/এলাকা: '.$v;
        }
        if (($po = $this->cleanPart($parts['post_office'] ?? null)) !== null) {
            $pieces[] = preg_match('/পোস্ট|ডাকঘর|post/iu', $po) ? $po : 'ডাকঘর: '.$po;
        }
        if (($un = $this->cleanPart($parts['union'] ?? null)) !== null) {
            $pieces[] = preg_match('/ইউনিয়ন|ইউনিয়ন|union/iu', $un) ? $un : 'ইউনিয়ন: '.$un;
        }
        if (($t = $this->cleanPart($parts['thana'] ?? null)) !== null) {
            $pieces[] = preg_match('/থানা|উপজেলা|thana|upazila/iu', $t) ? $t : 'থানা: '.$t;
        }
        if (($d = $this->cleanPart($parts['district'] ?? null)) !== null) {
            $pieces[] = preg_match('/জেলা|district/iu', $d) ? $d : 'জেলা: '.$d;
        }

        return implode(', ', $pieces);
    }

    public function extractDistrict(string $text): ?string
    {
        // 1. Explicit label: "জেলা: বরিশাল" / "district: Bogura" / "jela: পিরিজপুর"
        if (preg_match('/(?:জেলা|জেল|জীলা|\bdistrict\b|\bjela\b|\bzila\b|\bdist\.?)\s*[:：\-]?\s*([^\n,;।]{2,32})/iu', $text, $m)) {
            $cand = $this->cleanPart($m[1]);
            if ($cand !== null) {
                $matched = $this->matchDistrictName($cand);
                if ($matched !== null) {
                    return $matched;
                }
            }
        }

        // 2. Dictionary match across all 64 districts (handles rural spellings like পিরিজপুর -> পিরোজপুর)
        $dictMatch = $this->matchDistrictName($text);
        if ($dictMatch !== null) {
            return $dictMatch;
        }

        // 3. Infer district from known unambiguous thana (e.g. "মাথবদী" -> নরসিংদী, "মঠবাড়িয়া" -> পিরোজপুর)
        $known = $this->matchKnownThana($text);
        if ($known !== null && $known['district'] !== null) {
            return $known['district'];
        }

        return null;
    }

    private function matchDistrictName(string $text): ?string
    {
        $low = mb_strtolower($text);
        foreach (self::DISTRICTS as $canonical => $variants) {
            foreach ($variants as $v) {
                if (preg_match('/^[a-z0-9\s\'\-]+$/', $v)) {
                    if (preg_match('/(?<![a-z])'.preg_quote($v, '/').'(?![a-z])/iu', $low)) {
                        return $canonical;
                    }
                } elseif (str_contains($low, $v)) {
                    return $canonical;
                }
            }
        }

        return null;
    }

    /** @return array{thana: string, district: ?string}|null */
    private function matchKnownThana(string $text): ?array
    {
        $low = mb_strtolower($text);
        foreach (self::KNOWN_THANAS as $needle => $info) {
            if (preg_match('/^[a-z0-9\s\'\-]+$/', $needle)) {
                if (preg_match('/(?<![a-z])'.preg_quote($needle, '/').'(?![a-z])/iu', $low)) {
                    return $info;
                }
            } elseif (str_contains($low, $needle)) {
                return $info;
            }
        }

        return null;
    }

    /** @return array{thana: ?string, district: ?string} */
    public function extractThanaWithDistrict(string $text, ?string $knownDistrict = null): array
    {
        $thanaWork = $knownDistrict !== null ? $this->stripMatchedDistrict($text, $knownDistrict) : $text;
        $skipBefore = ['আমার', 'আপনার', 'কোন', 'গ্রাম', 'গ্রামের', 'গাম', 'জেলা', 'জীলা', 'এলাকা', 'বাসা', 'পোস্ট', 'ডাকঘর', 'বাজার', 'নাম', 'ও', 'আর', 'এবং', 'এর', 'থানা', 'তানা', 'উপজেলা'];

        // 0. Suffix form "<thana> থানা" BEFORE prefix form when:
        //    (a) a known thana immediately precedes "থানা" without a colon/dash after "থানা"
        //        (e.g. "জেলা সিলেট শাহপরান থানা বরগুনা ফলিক" -> thana="শাহপরান", village="বরগুনা ফলিক"!), OR
        //    (b) after stripping district, the text begins directly with "<word> থানা" (no "গ্রাম/এলাকা" prefix)
        //        and the word right after "থানা" is NOT a known thana.
        if (preg_match('/([^\s,;।\n\/:：\-]{2,25})\s+(?:থানা|তানা|উপজেলা|উপজিলা|\bthana\b|\bupazila\b)(?!\s*[:：\-])/iu', $thanaWork, $sm, PREG_OFFSET_CAPTURE)) {
            $cand = $this->cleanPart($sm[1][0]);
            $offset = (int) $sm[0][1];
            $startsClean = trim(substr($thanaWork, 0, $offset)) === '';
            if ($cand !== null && mb_strlen($cand) >= 2 && ! in_array($cand, $skipBefore, true)) {
                $normBefore = $this->matchKnownThana($cand);
                if ($normBefore !== null) {
                    return $normBefore;
                }
                if ($startsClean) {
                    $afterText = trim(substr($thanaWork, $offset + strlen($sm[0][0])));
                    $afterFirst = preg_split('/[\s,;।\n\/]+/u', $afterText)[0] ?? '';
                    if ($afterFirst === '' || $this->matchKnownThana($afterFirst) === null) {
                        return ['thana' => $cand, 'district' => null];
                    }
                }
            }
        }

        // 1. Explicit label AFTER keyword ("থানা-হাতিয়া", "থানা: সাভার", "থানা শাহপরান", "তানা আকবরশা")
        // so an explicit thana ALWAYS beats a bazar name like "ভৈরব বাজার" in the village field!
        if (preg_match('/(?:থানা|তানা|উপজেলা|উপজিলা|পৌরসভা|\bthana\b|\bupazila\b|\bupozila\b|\bp\.?s\.?\b)\s*[:：\-]?\s*([^\n,;।\/]{2,40})/iu', $text, $m)) {
            $raw = trim($m[1]);
            $raw = (string) preg_replace('/\s*(?:জেলা|জীলা|গ্রাম|গাম|বাজার|পোস্ট|ডাকঘর|ইউনিয়ন|ওয়ার্ড|ফোন|মোবাইল|নাম|তাহি|\bdistrict\b|\bjela\b|\bvillage\b|\bgram\b|\bpost\b).*$/iu', '', $raw);
            foreach (self::DISTRICTS as $variants) {
                foreach ($variants as $v) {
                    if (mb_strlen($v) >= 4) {
                        $raw = (string) preg_replace('/\s+'.preg_quote($v, '/').'.*$/iu', '', $raw);
                    }
                }
            }
            $clean = $this->cleanPart($raw);
            if ($clean !== null && mb_strlen($clean) >= 2 && ! in_array($clean, ['গ্রামের', 'নাম', 'হল', 'হলো'], true)) {
                $words = preg_split('/\s+/u', $clean) ?: [];
                if (count($words) > 2) {
                    $clean = implode(' ', array_slice($words, 0, 2));
                }
                // Normalize spelling via KNOWN_THANAS if it matches (e.g. "আকবরশা" -> "আকবরশাহ", "মাথবদী" -> "মাধবদী")
                $norm = $this->matchKnownThana($clean);

                return $norm ?? ['thana' => $clean, 'district' => null];
            }
        }

        // 2. Explicit label BEFORE keyword fallback ("কয়রা থানা", "মাধবদী থানা", "সাভার উপজেলা")
        if (preg_match('/([^\s,;।\n\/]{2,25})\s+(?:থানা|উপজেলা|উপজিলা|\bthana\b|\bupazila\b)/iu', $thanaWork, $m)) {
            $cand = $this->cleanPart($m[1]);
            if ($cand !== null && mb_strlen($cand) >= 2 && ! in_array($cand, $skipBefore, true)) {
                $norm = $this->matchKnownThana($cand);

                return $norm ?? ['thana' => $cand, 'district' => null];
            }
        }

        // 3. Known police thana / upazila dictionary match even WITHOUT "থানা" word (e.g. "মাথবদী" -> মাধবদী, নরসিংদী)
        $known = $this->matchKnownThana($text);
        if ($known !== null) {
            return $known;
        }

        // 4. Known urban area acting as thana
        $area = $this->extractUrbanArea($text);
        if ($area !== null) {
            return ['thana' => $area, 'district' => null];
        }

        return ['thana' => null, 'district' => null];
    }

    public function extractThana(string $text): ?string
    {
        return $this->extractThanaWithDistrict($text)['thana'];
    }

    public function extractVillage(string $text, ?string $district = null, ?string $thana = null): ?string
    {
        // 1a. Prefer explicit village/house/road/bazar label over union/post-office when both appear
        // (e.g. "ইউনিয়ন: কুসুম্বা গ্রাম: ঢাকার পাড়া" -> keep "গ্রাম: ঢাকার পাড়া" instead of stopping at "ইউনিয়ন: কুসুম্বা"!).
        if (preg_match('/(?:গ্রাম|গাম|গ্রাঃ|গ্রা\.|বাসা|হোল্ডিং|রোড|সেক্টর|ব্লক|পাড়া|পারা|মহল্লা|এলাকা|বাজার|\bvillage\b|\bvill\.?\b|\bgram\b|\barea\b|\bbazar\b|\bpara\b|\bhouse\b|\broad\b)\s*[:：\-]?\s*([^\n,;।]{2,60})/iu', $text, $m)) {
            $raw = trim($m[0]);
            $raw = (string) preg_replace('/\s*(?:থানা|তানা|উপজেলা|জেলা|জীলা|ফোন|মোবাইল|নাম|\bthana\b|\bupazila\b|\bdistrict\b|\bjela\b).*$/iu', '', $raw);
            $clean = $this->cleanPart($raw);
            if ($clean !== null && mb_strlen($clean) >= 3 && ! preg_match('/^(?:গ্রাম|গ্রামের|এলাকা|বাসা|বাজার)(?:\s*[:：\-]?\s*(?:বল|ব|কি|কী|নাম))?$/iu', $clean)) {
                return $clean;
            }
        }
        // 1b. Secondary fallback: post office / union label when no explicit গ্রাম/এলাকা was written
        if (preg_match('/(?:পোস্ট|ডাকঘর|ইউনিয়ন|\bpost\b|\bunion\b)\s*[:：\-]?\s*([^\n,;।]{2,60})/iu', $text, $m)) {
            $raw = trim($m[0]);
            $raw = (string) preg_replace('/\s*(?:থানা|তানা|উপজেলা|জেলা|জীলা|ফোন|মোবাইল|নাম|\bthana\b|\bupazila\b|\bdistrict\b|\bjela\b).*$/iu', '', $raw);
            $clean = $this->cleanPart($raw);
            if ($clean !== null && mb_strlen($clean) >= 3) {
                return $clean;
            }
        }

        // 2. Suffix-based village/bazar/colony/market/para/house token (e.g. "বিশ্ব কলোনি", "মহিপুর বাজার", "মির্জাপুর বাজার")
        // Strip explicit "থানা <thana>" labels first, and only strip bare thana when NOT followed by a village/bazar suffix!
        $suffixWork = $text;
        if ($thana !== null) {
            $qThana = preg_quote($thana, '/');
            $suffixWork = (string) preg_replace('/(?:থানা|তানা|উপজেলা|উপজিলা)\s*[:：\-]?\s*'.$qThana.'(?![\p{L}\p{M}]|\s*(?:বাজার|কলোনি|মার্কেট|পাড়া|পারা|মোড়|রোড|হাট|bazar|market))/iu', ' ', $suffixWork);
            $suffixWork = (string) preg_replace('/'.$qThana.'(?![\p{L}\p{M}]|\s*(?:বাজার|কলোনি|মার্কেট|পাড়া|পারা|মোড়|রোড|হাট|bazar|market))/iu', ' ', $suffixWork);
        }
        if ($district !== null) {
            $suffixWork = $this->stripMatchedDistrict($suffixWork, $district);
        }
        if (preg_match('/([^\n,;।\/]{2,35}(?:বাজার|কলোনি|মার্কেট|পাড়া|পারা|নগর|চর|হাট|বাড়ি|বাড়ী|বাগান|তলা|মোড়|গেট|রোড|এভিনিউ|লেন|টেলিকম|bazar|market|colony|para|nagar|more|road))(?![\p{L}\p{M}])/iu', $suffixWork, $m)) {
            $cand = $this->cleanPart($m[1]);
            if ($cand !== null && $cand !== $district && $cand !== $thana) {
                $cand = (string) preg_replace('/^(?:থানা|তানা|উপজেলা|জেলা)\s*[:：\-]?\s*/iu', '', $cand);
                $cand = $this->cleanPart($cand);
                if ($cand !== null && mb_strlen($cand) >= 3) {
                    return $cand;
                }
            }
        }

        return null;
    }

    private function extractUrbanArea(string $text): ?string
    {
        $low = mb_strtolower($text);
        foreach (self::URBAN_AREAS as $area) {
            if (preg_match('/^[a-z\s]+$/', $area)) {
                if (preg_match('/\b'.preg_quote($area, '/').'\b/iu', $low)) {
                    return ucfirst($area);
                }
            } elseif (str_contains($low, $area)) {
                return $area;
            }
        }

        return null;
    }

    /**
     * Urban street addresses like "House 12, Road 4, Mirpur, Dhaka" or
     * "বাসা ১০, রোড ৫, উত্তরা, ঢাকা" are complete without a separate "গ্রাম" word.
     */
    public function isCompleteUrbanAddress(string $text, ?string $district = null): bool
    {
        $hasStreet = (bool) preg_match('/(?:বাসা|হোল্ডিং|রোড|সেক্টর|ব্লক|ফ্ল্যাট|হাউজ|লেন|\bhouse\b|\broad\b|\bsector\b|\bblock\b|\bflat\b|\bholding\b)/iu', $text);
        $hasCity = ($district !== null) || ($this->extractDistrict($text) !== null);
        $hasArea = ($this->extractUrbanArea($text) !== null) || (substr_count($text, ',') >= 2);

        return $hasStreet && $hasCity && $hasArea;
    }

    private function stripMatchedDistrict(string $text, string $canonicalDistrict): string
    {
        $out = (string) preg_replace('/(?:জেলা|জীলা|\bdistrict\b|\bjela\b|\bzila\b)\s*[:：\-]?/iu', ' ', $text);
        foreach (self::DISTRICTS[$canonicalDistrict] ?? [$canonicalDistrict] as $v) {
            $out = (string) preg_replace('/'.preg_quote($v, '/').'/iu', ' ', $out);
        }

        $out = (string) preg_replace('/\s+/u', ' ', $out);

        return (string) preg_replace('/^[\s,।.\-]+|[\s,।.\-]+$/u', '', $out);
    }

    private function stripMatchedThanaAndDistrict(string $text, string $thana, ?string $district): ?string
    {
        $out = $district !== null ? $this->stripMatchedDistrict($text, $district) : $text;
        $out = (string) preg_replace('/'.preg_quote($thana, '/').'\s+(?:থানা|তানা|উপজেলা|উপজিলা|\bthana\b|\bupazila\b)/iu', ' ', $out);
        $out = (string) preg_replace('/(?:থানা|তানা|উপজেলা|উপজিলা|\bthana\b|\bupazila\b)\s*[:：\-]?\s*'.preg_quote($thana, '/').'/iu', ' ', $out);
        $out = str_ireplace($thana, ' ', $out);
        foreach (self::KNOWN_THANAS as $needle => $info) {
            if ($info['thana'] === $thana) {
                $out = str_ireplace($needle, ' ', $out);
            }
        }
        $out = (string) preg_replace('/(?:থানা|তানা|উপজেলা|উপজিলা|\bthana\b|\bupazila\b)/iu', ' ', $out);
        $out = (string) preg_replace('/(?:অর্ডার\s*করতে\s*চাই|অর্ডার\s*কনফার্ম|অর্ডার\s*করব|অর্ডার\s*দিব|নিতে\s*চাই|নিব|নেব|কনফার্ম\s*করুন|কনফার্ম|পাঠিয়ে\s*দিন|পাঠান|দিবেন|ভাইয়া|ভাই|আপু|আমি|আমার|ঠিকানা|order\s*confirm|confirm|please|want\s*to\s*order)/iu', ' ', $out);

        return $this->cleanPart($out);
    }

    /** @return list<string> */
    private function splitSegments(string $text): array
    {
        $raw = preg_split('/[,;\n।\/]+/u', $text) ?: [];
        $out = [];
        foreach ($raw as $seg) {
            $c = $this->cleanPart($seg);
            if ($c !== null) {
                $out[] = $c;
            }
        }

        return $out;
    }

    private function cleanPart(?string $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $s = (string) preg_replace('/\s+/u', ' ', $val);
        $s = (string) preg_replace('/^[\s,।.;:\-\/]+|[\s,।.;:\-\/]+$/u', '', $s);

        return $s === '' ? null : $s;
    }

    private function looksLikeNonAddressChatter(string $text): bool
    {
        $low = mb_strtolower($text);

        return (bool) preg_match('/^(হাই|হ্যালো|hi|hello|ok|ওকে|আচ্ছা|জি|জ্বী|হ্যাঁ|হাঁ|না|দাম কত|price|কনফার্ম|confirm|ধন্যবাদ|thanks|কল|কি)$/iu', $low);
    }
}
