<?php

namespace App\Services\Ai;

use Carbon\Carbon;

/**
 * Deterministic Bengali / Banglish / English Pre-Order & Scheduled Dispatch Date Parser.
 *
 * Extracts future dispatch / delivery preferences from natural customer messages
 * using Asia/Dhaka timezone:
 *   - "জানুয়ারি সাত তারিখের আগে প্রোডাক্ট পাঠালে নিতে পারব না" -> delayed_dispatch (earliest_dispatch_date = next Jan 7)
 *   - "সাত তারিখে হাতে পেতে চাই" -> requested_delivery_date
 *   - "আগামী শুক্রবার পাঠাবেন" -> scheduled_dispatch (next Friday)
 *   - "দুই সপ্তাহ পরে পাঠাবেন" -> scheduled_dispatch (+14 days)
 *   - "আগামী মাসের ১ তারিখ" -> scheduled_dispatch (1st of next month)
 *   - "সাত তারিখে না, দশ তারিখে পাঠাবেন" -> updated date (10th)
 *   - "আর অপেক্ষা করতে হবে না, এখনই পাঠান" -> convert_to_regular = true
 *   - Rejects explicit past dates cleanly (never silently converts past date into an order).
 */
class ScheduledDispatchDateParser
{
    private const BANGLA_DIGITS = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    /** @var array<string, int> */
    private const DAY_WORDS = [
        'একত্রিশ' => 31, 'ত্রিশ' => 30, 'উনত্রিশ' => 29, 'আটাশ' => 28, 'সাতাশ' => 27, 'ছাব্বিশ' => 26,
        'পঁচিশ' => 25, 'পচিশ' => 25, 'চব্বিশ' => 24, 'তেইশ' => 23, 'বাইশ' => 22, 'একুশ' => 21,
        'বিশ' => 20, 'উনিশ' => 19, 'আঠারো' => 18, 'আঠার' => 18, 'সতেরো' => 17, 'সতের' => 17,
        'ষোলো' => 16, 'ষোল' => 16, 'পনেরো' => 15, 'পনের' => 15, 'চৌদ্দ' => 14, 'তেরো' => 13, 'তের' => 13,
        'বারো' => 12, 'বার' => 12, 'এগারো' => 11, 'এগার' => 11, 'দশ' => 10, 'নয়' => 9, 'নয়' => 9,
        'আট' => 8, 'সাত' => 7, 'ছয়' => 6, 'ছয়' => 6, 'পাঁচ' => 5, 'পাচ' => 5, 'চার' => 4,
        'তিন' => 3, 'দুই' => 2, 'এক' => 1, 'পহেলা' => 1, 'দোসরা' => 2, 'তেসরা' => 3,
        'first' => 1, 'second' => 2, 'third' => 3, 'fifth' => 5, 'seventh' => 7, 'tenth' => 10, 'fifteenth' => 15,
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'sat' => 7, 'shaat' => 7, 'dosh' => 10, 'ponero' => 15, 'bish' => 20, 'pach' => 5, 'ek' => 1,
    ];

    /** @var array<string, int> */
    private const MONTHS = [
        'জানুয়ারি' => 1, 'জানুয়ারি' => 1, 'জানুয়ারী' => 1, 'january' => 1, 'jan' => 1,
        'ফেব্রুয়ারি' => 2, 'ফেব্রুয়ারি' => 2, 'february' => 2, 'feb' => 2,
        'মার্চ' => 3, 'march' => 3, 'mar' => 3,
        'এপ্রিল' => 4, 'april' => 4, 'apr' => 4,
        'মে' => 5, 'may' => 5,
        'জুন' => 6, 'june' => 6, 'jun' => 6,
        'জুলাই' => 7, 'july' => 7, 'jul' => 7,
        'আগস্ট' => 8, 'অগাস্ট' => 8, 'august' => 8, 'aug' => 8,
        'সেপ্টেম্বর' => 9, 'september' => 9, 'sep' => 9, 'sept' => 9,
        'অক্টোবর' => 10, 'october' => 10, 'oct' => 10,
        'নভেম্বর' => 11, 'november' => 11, 'nov' => 11,
        'ডিসেম্বর' => 12, 'december' => 12, 'dec' => 12,
    ];

    /** @var array<string, int> Carbon dayOfWeek (0=Sun..6=Sat) */
    private const WEEKDAYS = [
        'রবিবার' => Carbon::SUNDAY, 'রবি' => Carbon::SUNDAY, 'sunday' => Carbon::SUNDAY, 'robibar' => Carbon::SUNDAY,
        'সোমবার' => Carbon::MONDAY, 'সোম' => Carbon::MONDAY, 'monday' => Carbon::MONDAY, 'sombar' => Carbon::MONDAY,
        'মঙ্গলবার' => Carbon::TUESDAY, 'মঙ্গল' => Carbon::TUESDAY, 'tuesday' => Carbon::TUESDAY, 'mongolbar' => Carbon::TUESDAY,
        'বুধবার' => Carbon::WEDNESDAY, 'বুধ' => Carbon::WEDNESDAY, 'wednesday' => Carbon::WEDNESDAY, 'budhbar' => Carbon::WEDNESDAY,
        'বৃহস্পতিবার' => Carbon::THURSDAY, 'thursday' => Carbon::THURSDAY, 'brihospotibar' => Carbon::THURSDAY,
        'শুক্রবার' => Carbon::FRIDAY, 'শুক্র' => Carbon::FRIDAY, 'friday' => Carbon::FRIDAY, 'shukrobar' => Carbon::FRIDAY,
        'শনিবার' => Carbon::SATURDAY, 'শনি' => Carbon::SATURDAY, 'saturday' => Carbon::SATURDAY, 'shonibar' => Carbon::SATURDAY,
    ];

    /**
     * Parse customer message(s) for scheduled dispatch / pre-order date intent.
     *
     * @return array{
     *     detected: bool,
     *     convert_to_regular: bool,
     *     is_past_date: bool,
     *     ambiguous: bool,
     *     classification: string,
     *     preorder_reason: ?string,
     *     dispatch_date: ?string,
     *     delivery_date: ?string,
     *     do_not_dispatch_before: ?string,
     *     note_bn: ?string,
     *     note_en: ?string,
     *     combined_note: ?string
     * }
     */
    public function parse(string $rawText, ?Carbon $nowDhaka = null): array
    {
        $now = ($nowDhaka ? $nowDhaka->copy() : Carbon::now('Asia/Dhaka'))->startOfDay();
        $empty = [
            'detected' => false,
            'convert_to_regular' => false,
            'is_past_date' => false,
            'ambiguous' => false,
            'classification' => 'regular',
            'preorder_reason' => null,
            'dispatch_date' => null,
            'delivery_date' => null,
            'do_not_dispatch_before' => null,
            'note_bn' => null,
            'note_en' => null,
            'combined_note' => null,
        ];

        $text = trim($rawText);
        if ($text === '') {
            return $empty;
        }

        $norm = strtr($text, self::BANGLA_DIGITS);
        $low = mb_strtolower($norm, 'UTF-8');

        // 0. Check if customer explicitly converts scheduled order back to immediate/regular dispatch
        if (preg_match('/(?:আর\s*অপেক্ষা\s*করতে\s*হবে\s*না|এখনই\s*পাঠান|এখনই\s*পাঠিয়ে\s*দিন|এখনই\s*ডেলিভারি|যত\s*দ্রুত\s*সম্ভব\s*পাঠান|ekhon(?:i|ei)?\s*pathan|send\s*now|ship\s*immediately|no\s*need\s*to\s*wait)/iu', $low)) {
            return array_merge($empty, ['detected' => true, 'convert_to_regular' => true, 'classification' => 'regular']);
        }

        // Handle date correction ("সাত তারিখে না, দশ তারিখে পাঠাবেন" -> focus on the affirmative part after negation)
        $target = $low;
        if (preg_match('/.*(?:তারিখ(?:ে|ের)?|date)\s*(?:না|নয়|নয়|na|not)\s*[,،\-]?\s*(.+)$/iu', $low, $cm)) {
            $target = trim($cm[1]);
        }

        // Detect intent signals
        $isDelayedBefore = (bool) preg_match('/(?:আগে\s*(?:[\p{L}\p{M}0-9\-]+\s+){0,3}(?:পাঠালে|পাঠাবেন\s*না|নিতে\s*পারব\s*না|কুরিয়ার|courier)|আগে\s*(?:পাঠালে|পাঠাবেন\s*না|নিতে\s*পারব\s*না|কুরিয়ার)|before\s+.{0,25}(?:not|can\'?t|cannot|don\'?t)|এর\s*আগে\s*না|এখন\s*বাড়িতে\s*নেই|বুক\s*করে\s*রাখেন|এখন\s*অর্ডার\s*রাখেন.*পরে\s*পাঠাবেন|বেতনের\s*পরে|পরে\s*নিতে\s*পারব)/iu', $low);
        $isDeliveryDate = (bool) preg_match('/(?:হাতে\s*পেতে\s*চাই|ডেলিভারি\s*চাই|delivery\s*chai|deliver\s*on|receive\s*on)/iu', $low);
        $hasScheduleCue = $isDelayedBefore || $isDeliveryDate || (bool) preg_match('/(?:পাঠাবেন|পাঠিয়েন|পাঠিয়ে\s*দিবেন|পাঠাইয়েন|কুরিয়ার\s*করবেন|প্রি-?অর্ডার|pre-?order|schedule|আগামী\s*(?:সপ্তাহ|মাস|শুক্র|শনি|রবি|সোম|মঙ্গল|বুধ|বৃহস্পতি)|সপ্তাহ\s*পরে|মাসের\s*শেষে|তারিখ(?:ে|ের)?\s*(?:পাঠা|আগে|পরে|নিব|নিতে))/iu', $low);

        if (! $hasScheduleCue) {
            return $empty;
        }

        $parsedDate = null;
        $ambiguous = false;
        $isPast = false;

        // 1. Explicit ISO / DD-MM-YYYY date (e.g. 2027-01-07 or 07/01/2027)
        if (preg_match('/\b(20\d{2})-(\d{1,2})-(\d{1,2})\b/', $target, $m)) {
            $parsedDate = Carbon::createFromDate((int) $m[1], (int) $m[2], (int) $m[3], 'Asia/Dhaka')->startOfDay();
            if ($parsedDate->lt($now)) {
                $isPast = true;
            }
        } elseif (preg_match('/\b(\d{1,2})[\/\-](\d{1,2})[\/\-](20\d{2})\b/', $target, $m)) {
            $parsedDate = Carbon::createFromDate((int) $m[3], (int) $m[2], (int) $m[1], 'Asia/Dhaka')->startOfDay();
            if ($parsedDate->lt($now)) {
                $isPast = true;
            }
        }

        // 2. Explicit past-date cues ("গত সপ্তাহে", "গতকাল", "yesterday", "last month")
        if ($parsedDate === null && preg_match('/(?:গত\s*(?:কাল|মাস|সপ্তাহ)|গতকাল|yesterday|last\s*(?:week|month|year))/iu', $low)) {
            $isPast = true;
        }

        // 3. Explicit Month + Day (in either order: "জানুয়ারি সাত তারিখ" / "৭ জানুয়ারি" / "7 January" / "January 7")
        if ($parsedDate === null && ! $isPast) {
            $foundMonth = null;
            foreach (self::MONTHS as $mWord => $mNum) {
                if (str_contains($target, $mWord)) {
                    $foundMonth = $mNum;
                    break;
                }
            }
            $foundDay = $this->extractDayNumber($target);

            if ($foundMonth !== null && $foundDay !== null && $foundDay >= 1 && $foundDay <= 31) {
                $year = $now->year;
                $cand = Carbon::createFromDate($year, $foundMonth, min($foundDay, Carbon::createFromDate($year, $foundMonth, 1)->daysInMonth), 'Asia/Dhaka')->startOfDay();
                if ($cand->lt($now)) {
                    $cand = Carbon::createFromDate($year + 1, $foundMonth, min($foundDay, Carbon::createFromDate($year + 1, $foundMonth, 1)->daysInMonth), 'Asia/Dhaka')->startOfDay();
                }
                $parsedDate = $cand;
            } elseif (preg_match('/(?:আগামী\s*মাস|next\s*month|porer\s*mash)/iu', $target)) {
                $nextMonth = $now->copy()->addMonthNoOverflow();
                $day = ($foundDay !== null && $foundDay >= 1 && $foundDay <= 31) ? min($foundDay, $nextMonth->daysInMonth) : 1;
                $parsedDate = $nextMonth->day($day)->startOfDay();
            } elseif (preg_match('/(?:মাসের\s*শেষ|month\s*end|end\s*of\s*(?:the\s*)?month)/iu', $target)) {
                $parsedDate = $now->copy()->endOfMonth()->startOfDay();
            } elseif (preg_match('/(?:(\d+|এক|দুই|তিন|চার|one|two|three|four|ek|dui|tin)\s*(?:সপ্তাহ|weeks?|soptaho)\s*(?:পরে|পর|later|after|pore))|(?:আগামী\s*সপ্তাহ|next\s*week|porer\s*soptaho)/iu', $target, $wm)) {
                $weeks = 1;
                if (! empty($wm[1])) {
                    $wToken = mb_strtolower(trim($wm[1]), 'UTF-8');
                    $weeks = is_numeric($wToken) ? max(1, min(12, (int) $wToken)) : (self::DAY_WORDS[$wToken] ?? 1);
                }
                $parsedDate = $now->copy()->addWeeks($weeks)->startOfDay();
            } else {
                // 4. Relative weekday ("আগামী শুক্রবার", "next Friday")
                foreach (self::WEEKDAYS as $wWord => $dow) {
                    if (str_contains($target, $wWord)) {
                        $cand = $now->copy()->next($dow)->startOfDay();
                        $parsedDate = $cand;
                        break;
                    }
                }
            }

            // 5. Bare day-of-month ("৭ তারিখ", "১০ তারিখের পরে") without month name
            if ($parsedDate === null && $foundDay !== null && $foundDay >= 1 && $foundDay <= 31 && preg_match('/(?:তারিখ|tarikh|date)/iu', $target)) {
                $candThisMonth = $now->copy()->day(min($foundDay, $now->daysInMonth))->startOfDay();
                if ($candThisMonth->gt($now)) {
                    $parsedDate = $candThisMonth;
                } else {
                    $nextM = $now->copy()->addMonthNoOverflow();
                    $parsedDate = $nextM->day(min($foundDay, $nextM->daysInMonth))->startOfDay();
                }
                $ambiguous = true; // month was inferred, AI should explicitly confirm the month/date
            }
        }

        if ($isPast) {
            return array_merge($empty, [
                'detected' => true,
                'is_past_date' => true,
                'classification' => 'invalid_past_date',
            ]);
        }

        if ($parsedDate === null) {
            return array_merge($empty, [
                'detected' => $isDelayedBefore || $isDeliveryDate,
                'ambiguous' => true,
                'classification' => $isDelayedBefore ? 'delayed_dispatch' : ($isDeliveryDate ? 'requested_delivery_date' : 'scheduled_order'),
            ]);
        }

        $dateIso = $parsedDate->toDateString();
        $datePretty = $parsedDate->format('d M Y');
        $classification = $isDelayedBefore
            ? 'delayed_dispatch'
            : ($isDeliveryDate ? 'requested_delivery_date' : 'scheduled_order');
        $reason = $isDeliveryDate ? 'requested_delivery_date' : 'scheduled_dispatch';

        // If customer wants DELIVERY on date X (not dispatch), realistic dispatch is typically 1-2 days earlier unless today/tomorrow
        $dispatchDateIso = $dateIso;
        if ($isDeliveryDate && $parsedDate->diffInDays($now) >= 2) {
            $dispatchDateIso = $parsedDate->copy()->subDay()->toDateString();
        }

        $noteBn = $isDelayedBefore
            ? "কাস্টমার {$datePretty} তারিখের আগে প্রোডাক্ট নিতে পারবেন না। {$dateIso} তারিখের আগে প্রোডাক্ট courier বা dispatch করবেন না।"
            : ($isDeliveryDate
                ? "কাস্টমার {$datePretty} তারিখে ডেলিভারি হাতে পেতে চান (নির্ধারিত dispatch: {$dispatchDateIso})। আগে পাঠাবেন না।"
                : "কাস্টমারের অনুরোধ অনুযায়ী নির্ধারিত dispatch তারিখ: {$datePretty} ({$dateIso})। এর আগে courier করবেন না।");

        $noteEn = "AI Scheduled Dispatch — Do not dispatch before: {$dispatchDateIso}. Requested date: {$dateIso} ({$classification}).";

        return [
            'detected' => true,
            'convert_to_regular' => false,
            'is_past_date' => false,
            'ambiguous' => $ambiguous,
            'classification' => $classification,
            'preorder_reason' => $reason,
            'dispatch_date' => $dispatchDateIso,
            'delivery_date' => $isDeliveryDate ? $dateIso : null,
            'do_not_dispatch_before' => $dispatchDateIso,
            'note_bn' => $noteBn,
            'note_en' => $noteEn,
            'combined_note' => $noteBn."\n".$noteEn,
        ];
    }

    private function extractDayNumber(string $text): ?int
    {
        // Numeric day near "তারিখ" / month / "আগে" / "পরে"
        if (preg_match('/\b([1-2]?\d|3[01])\s*(?:st|nd|rd|th)?\s*(?:তারিখ|tarikh|জানুয়ারি|জানুয়ারি|ফেব্রুয়ারি|মার্চ|এপ্রিল|মে|জুন|জুলাই|আগস্ট|সেপ্টেম্বর|অক্টোবর|নভেম্বর|ডিসেম্বর|jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)/iu', $text, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/(?:জানুয়ারি|জানুয়ারি|ফেব্রুয়ারি|মার্চ|এপ্রিল|মে|জুন|জুলাই|আগস্ট|সেপ্টেম্বর|অক্টোবর|নভেম্বর|ডিসেম্বর|january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|oct|nov|dec)\s*([1-2]?\d|3[01])\b/iu', $text, $m)) {
            return (int) $m[1];
        }
        // Bengali/English number word near "তারিখ" or month
        foreach (self::DAY_WORDS as $word => $num) {
            if (preg_match('/(?:' . preg_quote($word, '/') . ')\s*(?:তারিখ|tarikh|জানুয়ারি|জানুয়ারি|ফেব্রুয়ারি|মার্চ|এপ্রিল|মে|জুন|জুলাই|আগস্ট|সেপ্টেম্বর|অক্টোবর|নভেম্বর|ডিসেম্বর|jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)/iu', $text)) {
                return $num;
            }
            if (preg_match('/(?:জানুয়ারি|জানুয়ারি|ফেব্রুয়ারি|মার্চ|এপ্রিল|মে|জুন|জুলাই|আগস্ট|সেপ্টেম্বর|অক্টোবর|নভেম্বর|ডিসেম্বর|january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|oct|nov|dec)\s*(?:' . preg_quote($word, '/') . ')\b/iu', $text)) {
                return $num;
            }
        }

        return null;
    }
}
