<?php

namespace App\Services;

/**
 * Parses and validates Bangladeshi customer names and 5-part rural/urban
 * delivery addresses across messy, unlabelled, broken-spelling messages
 * (especially from rural TikTok & Facebook buyers).
 *
 * Mandatory 5 fields for order confirmation:
 *   1. Customer real name (never synthetic handles like "user1482232415156")
 *   2. 11-digit BD mobile phone
 *   3. Village / Area / Bazar / Para / House-Road
 *   4. Thana / Upazila
 *   5. District (all 64 districts of Bangladesh)
 */
class RuralAddressParser
{
    /** @var array<string, list<string>> Canonical Bangla district => matching patterns (Bangla + English + rural spellings) */
    public const DISTRICTS = [
        'ঢাকা' => ['ঢাকা', 'dhaka', 'daka'],
        'গাজীপুর' => ['গাজীপুর', 'গাজিপুর', 'gazipur', 'gajipur'],
        'নারায়ণগঞ্জ' => ['নারায়ণগঞ্জ', 'নারায়নগঞ্জ', 'নারায়নগঞ্জ', 'নারায়ণগঞ্জ', 'narayanganj', 'narayangonj'],
        'নরসিংদী' => ['নরসিংদী', 'নরসিংদি', 'narsingdi', 'norshingdi'],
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
        'পিরোজপুর' => ['পিরোজপুর', 'pirojpur', 'perojpur'],
        'ঝালকাঠি' => ['ঝালকাঠি', 'ঝালকাটি', 'jhalokati', 'jhalakathi', 'jhalokathi'],
        'ময়মনসিংহ' => ['ময়মনসিংহ', 'ময়মনসিংহ', 'ময়মনসিং', 'ময়মনসিং', 'mymensingh', 'moymonshing'],
        'জামালপুর' => ['জামালপুর', 'jamalpur'],
        'শেরপুর' => ['শেরপুর', 'sherpur'],
        'নেত্রকোণা' => ['নেত্রকোণা', 'নেত্রকোনা', 'netrokona', 'netrakona'],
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
     * Detect synthetic/auto-generated social usernames (e.g. "user1482232415156",
     * "md248979", "trdhjju5478", ".1414526", "TikTok user") that are NOT real names.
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
        // Pure digits/dots or leading dot + digits (".1414526")
        if (preg_match('/^[\d._\-@]+$/', $n)) {
            return true;
        }
        // Handle with 3+ trailing digits and no spaces ("md248979", "trdhjju5478", "shanti60287", "roni.mie4")
        if (! str_contains($n, ' ') && preg_match('/\d{3,}$/', $n)) {
            return true;
        }
        // Handle containing underscores/dots with digits ("mahabul.hassan84", "abdulahad.680")
        if (! str_contains($n, ' ') && preg_match('/[._]/', $n) && preg_match('/\d/', $n)) {
            return true;
        }

        return false;
    }

    /**
     * Parse village/area, thana/upazila, and district from free-form customer text
     * and merge with any previously captured parts on the conversation.
     *
     * @param  array{village?: ?string, thana?: ?string, district?: ?string}  $existing
     * @return array{village: ?string, thana: ?string, district: ?string, changed: bool, urban_complete: bool}
     */
    public function parseAndMerge(string $text, array $existing = [], ?string $phone = null, ?string $statedName = null): array
    {
        $prev = [
            'village' => $this->cleanPart($existing['village'] ?? null),
            'thana' => $this->cleanPart($existing['thana'] ?? null),
            'district' => $this->cleanPart($existing['district'] ?? null),
        ];

        $work = $text;
        if ($phone !== null && $phone !== '') {
            $work = str_replace($phone, ' ', $work);
        }
        // Strip normalized/Bangla mobile numbers & +880 forms from working address text
        $work = (string) preg_replace('/(?:\+?88)?\s*01[3-9][\d\s\-]{8,12}/u', ' ', $work);
        $work = (string) preg_replace('/(?:\+?৮৮)?\s*০১[৩-৯][০-৯\s\-]{8,12}/u', ' ', $work);
        if ($statedName !== null && $statedName !== '') {
            $work = str_replace($statedName, ' ', $work);
        }

        // Remove explicit name/phone segments so they never pollute village/thana
        $work = (string) preg_replace('/(?:আমার\s+নাম|নাম|amar\s+nam|amr\s+nam|my\s+name(?:\s+is)?|\bname\b)\s*[:：\-]?\s*[^\n,;।]+/iu', ' ', $work);
        $work = (string) preg_replace('/(?:ফোন|মোবাইল|নাম্বার|নম্বর|\bphone\b|\bmobile\b|\bnumber\b)\s*[:：\-]?/iu', ' ', $work);

        $district = $this->extractDistrict($work);
        $thana = $this->extractThana($work);
        $village = $this->extractVillage($work, $district, $thana);

        // If customer sent a short single-part reply (e.g. just "পাথরঘাটা" or "সদর" or "মির্জাপুর বাজার")
        // while we already have other parts, infer what part it fills if nothing was labelled!
        $cleanBare = $this->cleanPart($work);
        $looksLikePersonName = $cleanBare !== null
            && (bool) preg_match('/^(?:মোঃ|মো:|মো\.|মোহাম্মদ|মোসাঃ|মোসা:|মোসাম্মৎ|শ্রী|md\.?|mst\.?|mohammad|muhammad|mr\.?|mrs\.?)\s+/iu', $cleanBare);
        if ($cleanBare !== null && ! $looksLikePersonName && mb_strlen($cleanBare) >= 2 && mb_strlen($cleanBare) <= 80 && ! $this->looksLikeNonAddressChatter($cleanBare)) {
            if ($district === null && $thana === null && $village === null) {
                // Single unlabelled location token: fill whichever address piece is still missing
                if ($prev['district'] !== null && $prev['thana'] !== null && $prev['village'] === null) {
                    $village = $cleanBare;
                } elseif ($prev['district'] !== null && $prev['thana'] === null && $prev['village'] !== null) {
                    $thana = $cleanBare;
                } elseif ($prev['district'] !== null && $prev['thana'] === null && $prev['village'] === null) {
                    // Could be "thana, village" or single word
                    $segs = $this->splitSegments($cleanBare);
                    if (count($segs) >= 2) {
                        $village = $segs[0];
                        $thana = $segs[1];
                    }
                }
            } elseif ($district !== null && $thana === null && $village === null) {
                // Message had a district + leftover words (e.g. "পটুয়াখালী কলাপাড়া মহিপুর বাজার" or "বগুড়া শেরপুর")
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
                        // Two distinct place tokens alongside district (e.g. "কলাপাড়া মহিপুর")
                        $thana = $tokens[0];
                        $village = $tokens[1];
                    } else {
                        // Only 1 token alongside district (e.g. "সাভার, ঢাকা" -> thana/area only, village still missing!)
                        if ($prev['thana'] === null) {
                            $thana = $segs[0];
                        } elseif ($prev['village'] === null) {
                            $village = $segs[0];
                        }
                    }
                }
            } elseif ($thana !== null && $village === null) {
                // Message had explicit thana (e.g. "বিশ্ব কলোনি থানা আকবরশাহ চট্টগ্রাম") -> leftover before/after thana is village/area!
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

        $merged = [
            'village' => $village ?? $prev['village'],
            'thana' => $thana ?? $prev['thana'],
            'district' => $district ?? $prev['district'],
        ];
        $changed = $merged !== $prev;

        return [
            'village' => $merged['village'],
            'thana' => $merged['thana'],
            'district' => $merged['district'],
            'changed' => $changed,
            'urban_complete' => $urbanComplete,
        ];
    }

    /**
     * Return which of ['village', 'thana', 'district'] are still missing.
     *
     * @param  array{village?: ?string, thana?: ?string, district?: ?string}  $parts
     * @return list<string>
     */
    public function missingAddressParts(array $parts, ?string $rawAddress = null): array
    {
        if ($rawAddress !== null && $rawAddress !== '' && $this->isCompleteUrbanAddress($rawAddress, $parts['district'] ?? null)) {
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
            $pieces[] = preg_match('/গ্রাম|বাসা|রোড|হোল্ডিং|বাজার|পাড়া|এলাকা|সেক্টর|ব্লক|house|road|village|bazar/iu', $v)
                ? $v
                : 'গ্রাম/এলাকা: '.$v;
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
        // 1. Explicit label: "জেলা: বরিশাল" / "district: Bogura" / "jela: ..."
        if (preg_match('/(?:জেলা|জেল|জীলা|\bdistrict\b|\bjela\b|\bzila\b|\bdist\.?)\s*[:：\-]?\s*([^\n,;।]{2,32})/iu', $text, $m)) {
            $cand = $this->cleanPart($m[1]);
            if ($cand !== null) {
                $matched = $this->matchDistrictName($cand);
                if ($matched !== null) {
                    return $matched;
                }
                // Stop before next label if unrecognised
                $firstWord = preg_split('/\s+(?:থানা|তানা|উপজেলা|গ্রাম|বাজার|ফোন|মোবাইল|নাম|thana|upazila|village)/iu', $cand)[0] ?? $cand;
                $firstWord = $this->cleanPart($firstWord);
                if ($firstWord !== null && mb_strlen($firstWord) >= 3 && mb_strlen($firstWord) <= 25) {
                    return $firstWord;
                }
            }
        }

        // 2. Dictionary match across all 64 districts
        return $this->matchDistrictName($text);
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

    public function extractThana(string $text): ?string
    {
        // Explicit label: "থানা: সাভার", "তানা আকবরশা", "উপজেলা: কলাপাড়া", "thana: ..."
        if (preg_match('/(?:থানা|তানা|উপজেলা|উপজিলা|পৌরসভা|\bthana\b|\bupazila\b|\bupozila\b|\bp\.?s\.?\b)\s*[:：\-]?\s*([^\n,;।]{2,40})/iu', $text, $m)) {
            $raw = trim($m[1]);
            // Cut before next label or district name
            $raw = (string) preg_replace('/\s*(?:জেলা|জীলা|গ্রাম|গাম|বাজার|পোস্ট|ডাকঘর|ইউনিয়ন|ওয়ার্ড|ফোন|মোবাইল|নাম|\bdistrict\b|\bjela\b|\bvillage\b|\bgram\b|\bpost\b).*$/iu', '', $raw);
            // Cut if a district name follows immediately after a space (e.g. "তানা আকবরশা চট্টগ্রাম")
            foreach (self::DISTRICTS as $variants) {
                foreach ($variants as $v) {
                    if (mb_strlen($v) >= 4) {
                        $raw = (string) preg_replace('/\s+'.preg_quote($v, '/').'.*$/iu', '', $raw);
                    }
                }
            }
            $clean = $this->cleanPart($raw);
            if ($clean !== null && mb_strlen($clean) >= 2) {
                // Keep at most 2 words for unlabelled continuation ("আকবরশা সেভেন মার্কেট" -> "আকবরশা")
                $words = preg_split('/\s+/u', $clean) ?: [];
                if (count($words) > 2) {
                    $clean = implode(' ', array_slice($words, 0, 2));
                }

                return $clean;
            }
        }

        // Known urban area acting as thana when paired with a district
        $area = $this->extractUrbanArea($text);
        if ($area !== null) {
            return $area;
        }

        return null;
    }

    public function extractVillage(string $text, ?string $district = null, ?string $thana = null): ?string
    {
        // 1. Explicit village/area/bazar/para/house/road label
        if (preg_match('/(?:গ্রাম|গাম|গ্রাঃ|গ্রা\.|এলাকা|বাজার|পাড়া|পারা|মহল্লা|বাসা|হোল্ডিং|রোড|সেক্টর|ব্লক|পোস্ট|ডাকঘর|ইউনিয়ন|\bvillage\b|\bvill\.?\b|\bgram\b|\barea\b|\bbazar\b|\bpara\b|\bhouse\b|\broad\b)\s*[:：\-]?\s*([^\n,;।]{2,60})/iu', $text, $m)) {
            $raw = trim($m[0]);
            $raw = (string) preg_replace('/\s*(?:থানা|তানা|উপজেলা|জেলা|জীলা|ফোন|মোবাইল|নাম|\bthana\b|\bupazila\b|\bdistrict\b|\bjela\b).*$/iu', '', $raw);
            $clean = $this->cleanPart($raw);
            if ($clean !== null && mb_strlen($clean) >= 3) {
                return $clean;
            }
        }

        // 2. Suffix-based village/bazar/colony/market/para/house token (e.g. "বিশ্ব কলোনি", "মহিপুর বাজার", "সেভেন মার্কেট")
        if (preg_match('/([^\n,;।]{2,35}(?:বাজার|কলোনি|মার্কেট|পাড়া|পারা|নগর|চর|হাট|বাড়ি|বাড়ী|বাগান|তলা|মোড়|গেট|রোড|এভিনিউ|লেন|bazar|market|colony|para|nagar|more|road))/iu', $text, $m)) {
            $cand = $this->cleanPart($m[1]);
            if ($cand !== null && $cand !== $district && $cand !== $thana) {
                // Remove leading district/thana prefix if jammed together
                if ($district !== null) {
                    $cand = trim(str_ireplace($district, '', $cand));
                }
                if ($thana !== null) {
                    $cand = trim(str_ireplace($thana, '', $cand));
                }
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
        $out = (string) preg_replace('/(?:থানা|তানা|উপজেলা|উপজিলা|\bthana\b|\bupazila\b)\s*[:：\-]?\s*'.preg_quote($thana, '/').'/iu', ' ', $out);
        $out = str_ireplace($thana, ' ', $out);
        // Strip non-location order chatter so words like "নিতে চাই" / "অর্ডার করব" never get misread as a village name!
        $out = (string) preg_replace('/(?:অর্ডার\s*করতে\s*চাই|অর্ডার\s*কনফার্ম|অর্ডার\s*করব|অর্ডার\s*দিব|নিতে\s*চাই|নিব|নেব|কনফার্ম\s*করুন|কনফার্ম|পাঠিয়ে\s*দিন|পাঠান|দিবেন|ভাইয়া|ভাই|আপু|আমি|আমার|ঠিকানা|order\s*confirm|confirm|please|want\s*to\s*order)/iu', ' ', $out);

        return $this->cleanPart($out);
    }

    /** @return list<string> */
    private function splitSegments(string $text): array
    {
        $raw = preg_split('/[,;\n।]+/u', $text) ?: [];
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
        $s = (string) preg_replace('/^[\s,।.;:\-]+|[\s,।.;:\-]+$/u', '', $s);

        return $s === '' ? null : $s;
    }

    private function looksLikeNonAddressChatter(string $text): bool
    {
        $low = mb_strtolower($text);

        return (bool) preg_match('/^(হাই|হ্যালো|hi|hello|ok|ওকে|আচ্ছা|জি|জ্বী|হ্যাঁ|হাঁ|না|দাম কত|price|কনফার্ম|confirm|ধন্যবাদ|thanks)$/iu', $low);
    }
}
