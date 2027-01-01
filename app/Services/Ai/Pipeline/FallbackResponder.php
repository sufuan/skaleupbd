<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\Product;
use App\Services\Ai\SchemaGuard;

/**
 * Phase 4 Part B4 — Deterministic FallbackResponder (ZERO SILENCE GUARANTEE).
 *
 * Five-level ladder (works 100% deterministically even when LLM or provider is down):
 *   Level 1 — Full grounded answer from live tool data
 *   Level 2 — Partial answer + ONE clear clarifying question (ambiguous products, unmatched photo, unmapped post)
 *   Level 3 — Not understood -> helpful prompt + quick-reply buttons (top products, price, delivery, talk to person)
 *   Level 4 — No data / hard handoff / validator fail twice / LLM down -> deterministic holding line in customer's language
 *   Level 5 — SLA overdue & 24h window closing -> one final holding message inside the window (via ai:handoff-sla)
 *
 * Holding-line throttle rule:
 *   - FIRST holding reply for a handoff is ALWAYS sent immediately.
 *   - Subsequent customer messages while an open handoff exists receive at most ONE short reminder per 2 hours.
 *   - Never two different fallback messages for one turn.
 */
class FallbackResponder
{
    public const HOLDING_THROTTLE_HOURS = 2;

    /**
     * Level 2: Clarifying question for ambiguous candidates, unmatched photo, or unmapped post.
     *
     * @param  list<int>  $candidateProductIds
     * @return array{level: int, text: string, quick_replies: list<array{title: string, payload: string}>}
     */
    public function level2Clarify(
        int $businessId,
        string $language,
        string $reason,
        array $candidateProductIds = [],
        string $channel = 'facebook',
    ): array {
        $lang = $this->normLang($language);
        $names = [];
        if ($candidateProductIds !== []) {
            $names = Product::where('business_id', $businessId)
                ->whereIn('id', array_slice($candidateProductIds, 0, 3))
                ->pluck('name', 'id')
                ->all();
        }

        if ($names !== []) {
            $list = implode(' / ', array_values($names));
            $text = match ($lang) {
                'bn' => "আমাদের কাছে একাধিক অপশন আছে ({$list})। আপনি কোনটি সম্পর্কে জানতে চান?",
                'en' => "We have multiple matching options ({$list}). Which one would you like details for?",
                default => "Amader kache ekadhik option ache ({$list}). Apni konta somporke jante chan?",
            };

            $buttons = [];
            if (in_array($channel, ['facebook', 'instagram', 'whatsapp'], true)) {
                foreach (array_slice($names, 0, 3, true) as $pid => $pname) {
                    $buttons[] = ['title' => mb_substr((string) $pname, 0, 20, 'UTF-8'), 'payload' => 'PRODUCT_'.$pid];
                }
            }

            return ['level' => 2, 'text' => $text, 'quick_replies' => $buttons];
        }

        if ($reason === 'image_unmatched') {
            $text = match ($lang) {
                'bn' => 'ছবিটি দেখে নির্দিষ্ট পণ্যটি নিশ্চিত হতে পারিনি। দয়া করে পণ্যের নাম বা কোডটি জানাবেন?',
                'en' => 'I could not match the product from this photo. Could you please share the product name or code?',
                default => 'Chobita dekhe product ta nishchit hote parini. Doya kore product er nam ba code ta janaben?',
            };

            return ['level' => 2, 'text' => $text, 'quick_replies' => $this->level3Buttons($businessId, $lang, $channel)];
        }

        if ($reason === 'post_unmapped') {
            $text = match ($lang) {
                'bn' => 'কোন পণ্যটির কথা জানতে চাইছেন একটু নামটা বলবেন? তাহলে দাম ও স্টক জানিয়ে দিচ্ছি।',
                'en' => 'Could you please let me know which product name you are asking about so I can share the price and stock?',
                default => 'Kon product tar kotha jante chaichen ektu namta bolben? Tahole dam ar stock janiye dicchi.',
            };

            return ['level' => 2, 'text' => $text, 'quick_replies' => $this->level3Buttons($businessId, $lang, $channel)];
        }

        $text = match ($lang) {
            'bn' => 'আপনি কোন পণ্যটির দাম বা তথ্য জানতে চাইছেন একটু নামটা জানাবেন?',
            'en' => 'Which product would you like to know about? Please share the product name.',
            default => 'Apni kon product tar dam ba tottho jante chaichen ektu namta janaben?',
        };

        return ['level' => 2, 'text' => $text, 'quick_replies' => $this->level3Buttons($businessId, $lang, $channel)];
    }

    /**
     * Level 3: Not understood -> short prompt + quick-reply buttons.
     *
     * @return array{level: int, text: string, quick_replies: list<array{title: string, payload: string}>}
     */
    public function level3NotUnderstood(int $businessId, string $language, string $channel = 'facebook'): array
    {
        $lang = $this->normLang($language);
        $text = match ($lang) {
            'bn' => 'আপনাকে কীভাবে সাহায্য করতে পারি? নিচের অপশন থেকে বেছে নিন বা পণ্যের নাম লিখুন।',
            'en' => 'How can I help you today? Please choose an option below or type a product name.',
            default => 'Apnake kivabe shahajjo korte pari? Nicher option theke beche nin ba product er nam likhun.',
        };

        return [
            'level' => 3,
            'text' => $text,
            'quick_replies' => $this->level3Buttons($businessId, $lang, $channel),
        ];
    }

    /**
     * Level 4: Deterministic holding reply (ZERO LLM — works even when provider/LLM is down!).
     * Enforces the holding-line throttle rule: first holding reply always goes out
     * immediately; subsequent messages while a handoff is open get at most 1 short
     * reminder per 2 hours.
     *
     * @return array{level: int, text: string, throttled: bool, quick_replies: list<array{title: string, payload: string}>}
     */
    public function level4Holding(
        Conversation $conversation,
        string $language,
        string $reasonCode = 'general',
        ?Handoff $openHandoff = null,
    ): array {
        $lang = $this->normLang($language);

        // Check holding-line throttle on an existing open handoff.
        if ($openHandoff !== null && SchemaGuard::hasColumn('handoffs', 'last_holding_sent_at') && $openHandoff->last_holding_sent_at !== null) {
            if ($openHandoff->last_holding_sent_at->gt(now()->subHours(self::HOLDING_THROTTLE_HOURS))) {
                return [
                    'level' => 4,
                    'text' => '',
                    'throttled' => true,
                    'quick_replies' => [],
                ];
            }

            // More than 2 hours passed while handoff is still open -> short reminder.
            $reminder = match ($lang) {
                'bn' => 'আমাদের প্রতিনিধি আপনার বিষয়টি দেখছেন, খুব শীঘ্রই জানাবেন।',
                'en' => 'Our representative is still reviewing your request and will reply shortly.',
                default => 'Amader protinidhi apnar bishoyti dekhchen, khub shighroi janaben.',
            };

            return ['level' => 4, 'text' => $reminder, 'throttled' => false, 'quick_replies' => []];
        }

        // First holding reply (ALWAYS sent immediately!)
        if (in_array($reasonCode, ['tiktok_api_no_audio_url', 'platform_audio_unavailable', 'provider_no_audio'], true)) {
            $text = match ($lang) {
                'bn' => 'আপনার ভয়েস মেসেজটি এখানে শোনা যাচ্ছে না। অনুগ্রহ করে একটু লিখে পাঠাবেন, তাহলে আমি এখনই আপনাকে সাহায্য করতে পারব।',
                'en' => 'Your voice message cannot be played here. Could you please type your message so I can help you right away?',
                default => 'Apnar voice message ti ekhane shona jacche na. Onugroho kore ektu likhe pathaben, tahole ami ekhoni shahajjo korte parbo.',
            };
        } elseif ($reasonCode === 'voice_transcription_failed') {
            $text = match ($lang) {
                'bn' => 'আপনার ভয়েসটা পরিষ্কার বুঝতে পারিনি। দয়া করে আরেকবার বলবেন বা লিখে জানাবেন?',
                'en' => 'I could not understand your voice message clearly. Could you please say it again or type it out?',
                default => 'Apnar voice ta porishkar bujhte parini. Doya kore arekbar bolben ba likhe janaben?',
            };
        } elseif ($reasonCode === 'zero_points') {
            $text = match ($lang) {
                'bn' => 'আপনার অর্ডারের তথ্য পেয়েছি। একটু অপেক্ষা করুন, আমাদের প্রতিনিধি শীঘ্রই কনফার্ম করে জানাবেন।',
                'en' => 'We have received your order details. Please wait a moment, our representative will confirm it shortly.',
                default => 'Apnar order er tottho peyechi. Ektu opekkha korun, amader protinidhi shighroi confirm kore janaben.',
            };
        } elseif ($reasonCode === 'payment_proof') {
            $text = match ($lang) {
                'bn' => 'আপনার পেমেন্টের তথ্য পেয়েছি। একটু অপেক্ষা করুন, আমাদের প্রতিনিধি যাচাই করে শীঘ্রই জানাবেন।',
                'en' => 'We received your payment details. Please wait a moment while our representative verifies and replies.',
                default => 'Apnar payment er tottho peyechi. Ektu opekkha korun, amader protinidhi jachai kore shighroi janaben.',
            };
        } elseif (in_array($reasonCode, ['angry', 'complaint', 'refund', 'legal_threat'], true)) {
            $text = match ($lang) {
                'bn' => 'অসুবিধার জন্য আন্তরিকভাবে দুঃখিত। একটু অপেক্ষা করুন, আমাদের প্রতিনিধি শীঘ্রই আপনার সাথে কথা বলবেন।',
                'en' => 'We sincerely apologize for the inconvenience. Please wait a moment, our representative will assist you shortly.',
                default => 'Oshubidhar jonno antorikvabe dukkhito. Ektu opekkha korun, amader protinidhi shighroi apnar sathe kotha bolben.',
            };
        } else {
            $text = match ($lang) {
                'bn' => 'একটু অপেক্ষা করুন, আমাদের প্রতিনিধি শীঘ্রই জানাবেন।',
                'en' => 'Please wait a moment, our representative will get back to you shortly.',
                default => 'Ektu opekkha korun, amader protinidhi shighroi janaben.',
            };
        }

        return ['level' => 4, 'text' => $text, 'throttled' => false, 'quick_replies' => []];
    }

    /**
     * Level 5: Final holding message sent inside the closing 24h window when SLA is overdue.
     */
    public function level5WindowClosing(string $language): string
    {
        return match ($this->normLang($language)) {
            'bn' => 'দেরির জন্য দুঃখিত, আপনার অনুরোধটি জরুরি হিসেবে তালিকাভুক্ত করা হয়েছে। আমাদের প্রতিনিধি দ্রুত যোগাযোগ করবেন।',
            'en' => 'Sorry for the delay — your request has been marked urgent and our representative will contact you as soon as possible.',
            default => 'Derir jonno dukkhito, apnar onurodhti joruri hishebe mark kora hoyeche. Amader protinidhi druto jogajog korben.',
        };
    }

    /**
     * Outside business hours polite holding reply (when seller_settings.outside_hours_action = 'holding_reply').
     */
    public function outsideHoursHolding(string $language): string
    {
        return match ($this->normLang($language)) {
            'bn' => 'আমাদের দোকান এখন বন্ধ আছে। দোকান খোলার পর আমাদের প্রতিনিধি সবার আগে আপনার মেসেজের উত্তর দেবেন।',
            'en' => 'We are currently outside business hours. Our representative will reply as soon as we reopen.',
            default => 'Amader dokan ekhon bondho ache. Dokan kholar por amader protinidhi shobar age apnar message er uttor deben.',
        };
    }

    /**
     * @return list<array{title: string, payload: string}>
     */
    private function level3Buttons(int $businessId, string $lang, string $channel): array
    {
        if (! in_array($channel, ['facebook', 'instagram', 'whatsapp'], true)) {
            return [];
        }
        $max = $channel === 'whatsapp' ? 3 : 4;
        $buttons = [];

        $topProduct = Product::where('business_id', $businessId)->orderByDesc('stock_qty')->first(['id', 'name']);
        if ($topProduct) {
            $buttons[] = ['title' => mb_substr((string) $topProduct->name, 0, 20, 'UTF-8'), 'payload' => 'PRODUCT_'.$topProduct->id];
        }

        $defaults = match ($lang) {
            'bn' => [
                ['title' => 'দাম জানতে চাই', 'payload' => 'ASK_PRICE'],
                ['title' => 'ডেলিভারি চার্জ', 'payload' => 'ASK_DELIVERY'],
                ['title' => 'প্রতিনিধির সাথে কথা', 'payload' => 'TALK_HUMAN'],
            ],
            'en' => [
                ['title' => 'Check Price', 'payload' => 'ASK_PRICE'],
                ['title' => 'Delivery Charge', 'payload' => 'ASK_DELIVERY'],
                ['title' => 'Talk to a Person', 'payload' => 'TALK_HUMAN'],
            ],
            default => [
                ['title' => 'Dam Jante Chai', 'payload' => 'ASK_PRICE'],
                ['title' => 'Delivery Charge', 'payload' => 'ASK_DELIVERY'],
                ['title' => 'Manusher Sathe Kotha', 'payload' => 'TALK_HUMAN'],
            ],
        };

        foreach ($defaults as $b) {
            if (count($buttons) >= $max) {
                break;
            }
            $buttons[] = $b;
        }

        return $buttons;
    }

    private function normLang(string $lang): string
    {
        // Platform Business Rule: ALWAYS reply in natural Bengali script (বাংলা),
        // even when the customer wrote in English ("Hi", "Price?") or Banglish!
        return 'bn';
    }
}
