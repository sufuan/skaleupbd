<?php

namespace App\Http\Controllers;

use App\Services\Ai\Clients\GeminiClient;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\StorefrontTheme;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Real Gemini AI Storefront Design Assistant (POST /storefront/ai/command).
 *
 * Uses the platform's existing LLMClient (configured in Admin Settings -> AI Integration)
 * to interpret natural Bangla, Banglish, and English design requests across all 7 wizard
 * steps and the Store Editor, including click-to-select preview elements (header, headline,
 * button, font, text, footer, section). Falls back cleanly to deterministic parsing if
 * no LLM API key is active or the provider times out.
 *
 * Guardrail: never modifies live product prices, stock quantities, or delivery charges.
 */
class StorefrontAiController extends Controller
{
    private const ALLOWED_THEMES = ['noksha', 'focus', 'shohoj'];

    private const ALLOWED_PALETTES = ['plum', 'earth', 'ink'];

    private const ALLOWED_FONTS = ['classic', 'simple', 'literary'];

    private const ALLOWED_FONT_SIZES = ['small', 'medium', 'large'];

    private const ALLOWED_TONES = ['friendly', 'polite', 'offer'];

    private const ALLOWED_RADII_BTN = ['0px', '6px', '10px', '14px', '999px'];

    private const ALLOWED_RADII_CARD = ['0px', '8px', '14px', '20px'];

    private const ALLOWED_HEADLINE_SCALES = ['0.9', '1', '1.12', '1.25'];

    private const ALLOWED_ALIGNS = ['left', 'center', 'right'];

    private const ALLOWED_COLS = ['2', '3', '4'];

    private const ALLOWED_HERO_LAYOUTS = ['right', 'top', 'text'];

    public function __construct(private readonly LLMClient $llm) {}

    /**
     * Storefront-UI builder assistant. The model may ONLY return whitelisted
     * design tool calls; the builder applies them with its own validated
     * engine, so a reply can never touch prices, stock or delivery charges.
     * POST /storefront/ai/sfx -> { reply, toolCalls: [{name, args}] }
     */
    public function sfx(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:500'],
            'summary' => ['nullable', 'string', 'max:4000'],
            'target' => ['nullable', 'array'],
        ]);
        $prompt = trim((string) $data['message']);
        if (preg_match('/(দাম|টাকা|৳|price|discount|ছাড়|স্টক|stock|ডেলিভারি চার্জ|delivery charge)/iu', $prompt)) {
            return response()->json([
                'reply' => 'পণ্যের দাম, ডিসকাউন্ট, স্টক বা ডেলিভারি চার্জ এআই দিয়ে পরিবর্তন করা হয় না। এগুলো আপনার ইনভেন্টরি ও স্টোর সেটিংস থেকে আসে।',
                'toolCalls' => [],
            ]);
        }
        $target = is_array($data['target'] ?? null) ? $data['target'] : null;
        $targetLine = $target
            ? 'Selected element: sectionId='.preg_replace('/[^a-zA-Z]/', '', (string) ($target['sectionId'] ?? '')).', elementKind='.preg_replace('/[^a-zA-Z]/', '', (string) ($target['elementKind'] ?? ''))."\n"
            : '';

        $system = <<<'SYS'
You are the AI Design Assistant inside a store builder for Bangladeshi sellers. Sellers write Bangla, English or Banglish.
You may ONLY change the design by returning tool calls. Return ONLY valid JSON, no markdown:
{"reply":"one short friendly sentence in the seller's language","toolCalls":[{"name":"...","args":{...}}]}
Allowed tools and args:
- setTheme {primaryColor:"#RRGGBB", secondaryColor:"#RRGGBB"}
- setFont {fontFamily: one of "Plus Jakarta Sans","DM Sans","Outfit","Playfair Display","Hind Siliguri","Noto Sans Bengali"}
- updateText {sectionId, field: "promoTitle"|"title"|"subtitle"|"buttonText", value:"plain text", lang:"en"|"bn"}  (subtitle max 100 chars, buttonText max 20)
- switchTemplate {sectionId, template}  templates: intro: classic|modern|minimal; banners: grid-3|split-wide; categories: round-cards|square-cards; specialOffers: carousel-row|editorial-cards; exploreProducts: tabs-grid|minimal-list; testimonials: editorial-cards|minimal-list; offerBanner: banner-dark|banner-split; recentlyViewed: carousel-row|minimal-list; whyChooseUs: pillars-4|minimal-list; footer: footer-columns|footer-compact
- toggleSection {sectionId, visible:true|false}
- reorderSections {sectionId, direction:"up"|"down"}
- styleElement {sectionId, elementKind:"section"|"promoTitle"|"title"|"subtitle"|"button", backgroundColor?, textColor?, borderColor?, borderRadius?:"none"|"sm"|"md"|"lg"|"full", fontSize?:"sm"|"md"|"lg"|"xl", fontWeight?:"normal"|"medium"|"semibold"|"bold"|"extrabold", reset?:bool}
sectionId is one of: intro, banners, categories, specialOffers, exploreProducts, testimonials, offerBanner, recentlyViewed, whyChooseUs, footer.
Rules: never output HTML/CSS/code; never invent prices, discounts, stock or reviews; if a Selected element is given, apply the request to it unless the seller clearly means something else; if unsure, return empty toolCalls and ask one short clarifying question in reply.
SYS;

        $user = $targetLine.'Current store: '.mb_substr((string) ($data['summary'] ?? ''), 0, 4000)."\nSeller instruction: ".$prompt;

        $json = null;
        $llmError = null;
        try {
            $bizId = ShopContext::id($request);
            $resp = $this->llm->generateJson(new LLMRequest(
                taskType: 'light',
                prompt: $user,
                systemPrompt: $system,
                businessId: $bizId > 0 ? $bizId : null,
                temperature: 0.3,
                maxOutputTokens: 1200,
                expectJson: true,
            ));
            if ($resp->ok) {
                $json = is_array($resp->json) ? $resp->json : GeminiClient::decodeJsonBlock((string) $resp->text);
            } else {
                $llmError = $resp->errorMessage ?? 'llm_failed';
                Log::warning('storefront.ai.sfx_fallback', [
                    'provider' => $resp->provider,
                    'model' => $resp->model,
                    'error' => $llmError,
                    'latency_ms' => $resp->latencyMs,
                ]);
            }
        } catch (\Throwable $e) {
            $llmError = $e->getMessage();
            Log::warning('storefront.ai.sfx_exception', ['error' => mb_substr($llmError, 0, 200)]);
            $json = null;
        }
        if (! is_array($json)) {
            $json = $this->sfxDeterministicFallback($prompt, $target);
        }
        $allowed = ['setTheme', 'setFont', 'updateText', 'switchTemplate', 'toggleSection', 'reorderSections', 'styleElement'];
        $calls = [];
        foreach (array_slice((array) ($json['toolCalls'] ?? []), 0, 8) as $call) {
            if (is_array($call) && in_array($call['name'] ?? '', $allowed, true)) {
                $calls[] = ['name' => $call['name'], 'args' => (object) (is_array($call['args'] ?? null) ? $call['args'] : [])];
            }
        }

        return response()->json([
            'reply' => mb_substr(trim(strip_tags((string) ($json['reply'] ?? ''))), 0, 400),
            'toolCalls' => $calls,
        ]);
    }

    /**
     * Deterministic Bangla / Banglish / English design fallback for /storefront/ai/sfx
     * when the LLM provider times out, hits a rate limit, or returns non-JSON output.
     *
     * @param  array<string, mixed>|null  $target
     * @return array{reply: string, toolCalls: array<int, array{name: string, args: array<string, mixed>}>}
     */
    private function sfxDeterministicFallback(string $prompt, ?array $target): array
    {
        $low = mb_strtolower($prompt, 'UTF-8');
        $calls = [];
        $notes = [];

        $validSections = ['intro', 'banners', 'categories', 'specialOffers', 'exploreProducts', 'testimonials', 'offerBanner', 'recentlyViewed', 'whyChooseUs', 'footer'];
        $sectionId = is_string($target['sectionId'] ?? null) && in_array($target['sectionId'], $validSections, true)
            ? $target['sectionId']
            : null;
        $elementKind = is_string($target['elementKind'] ?? null) && in_array($target['elementKind'], ['section', 'promoTitle', 'title', 'subtitle', 'button'], true)
            ? $target['elementKind']
            : null;

        if ($sectionId === null) {
            if (preg_match('/(offer banner|অফার ব্যানার)/iu', $low)) {
                $sectionId = 'offerBanner';
            } elseif (preg_match('/(offer|অফার|deal)/iu', $low)) {
                $sectionId = 'specialOffers';
            } elseif (preg_match('/(categor|ক্যাটাগরি)/iu', $low)) {
                $sectionId = 'categories';
            } elseif (preg_match('/(testimonial|review|রিভিউ|মতামত)/iu', $low)) {
                $sectionId = 'testimonials';
            } elseif (preg_match('/(banner|ব্যানার)/iu', $low)) {
                $sectionId = 'banners';
            } elseif (preg_match('/(footer|ফুটার)/iu', $low)) {
                $sectionId = 'footer';
            } elseif (preg_match('/(recent|সম্প্রতি)/iu', $low)) {
                $sectionId = 'recentlyViewed';
            } elseif (preg_match('/(why|কেন আমাদের)/iu', $low)) {
                $sectionId = 'whyChooseUs';
            } elseif (preg_match('/(explore|product|পণ্য)/iu', $low)) {
                $sectionId = 'exploreProducts';
            }
        }

        if ($elementKind === null) {
            if (preg_match('/(button|বাটন|btn)/iu', $low)) {
                $elementKind = 'button';
            } elseif (preg_match('/(title|headline|শিরোনাম|হেডলাইন|টাইটেল)/iu', $low)) {
                $elementKind = 'title';
            } elseif (preg_match('/(subtitle|সাবটাইটেল)/iu', $low)) {
                $elementKind = 'subtitle';
            }
        }

        $targetSec = $sectionId ?? 'intro';

        // 1. Reset style
        if (preg_match('/(reset|রিসেট)/iu', $low) && ($target !== null || $elementKind !== null)) {
            $calls[] = [
                'name' => 'styleElement',
                'args' => ['sectionId' => $targetSec, 'elementKind' => $elementKind ?? 'section', 'reset' => true],
            ];
            $notes[] = 'স্টাইল রিসেট করা হয়েছে';
        }

        // 2. Colors
        $colorMap = [
            'লাল' => '#DC2626', 'lal' => '#DC2626', 'red' => '#DC2626',
            'সবুজ' => '#059669', 'sobuj' => '#059669', 'shobuj' => '#059669', 'green' => '#059669', 'emerald' => '#0F766E',
            'নীল' => '#2563EB', 'nil' => '#2563EB', 'neel' => '#2563EB', 'blue' => '#2563EB', 'navy' => '#1E3A8A',
            'বেগুনি' => '#6D28D9', 'beguni' => '#6D28D9', 'purple' => '#6D28D9', 'violet' => '#6D28D9',
            'কালো' => '#111827', 'kalo' => '#111827', 'black' => '#111827', 'ডার্ক' => '#111827', 'dark' => '#111827',
            'সাদা' => '#FFFFFF', 'sada' => '#FFFFFF', 'white' => '#FFFFFF',
            'কমলা' => '#EA580C', 'komola' => '#EA580C', 'orange' => '#EA580C',
            'গোলাপি' => '#DB2777', 'golapi' => '#DB2777', 'pink' => '#DB2777', 'rose' => '#BE123C',
            'মেরুন' => '#881337', 'maroon' => '#881337',
            'হলুদ' => '#CA8A04', 'holud' => '#CA8A04', 'yellow' => '#CA8A04', 'gold' => '#B45309',
            'ক্রিম' => '#FAF7F2', 'cream' => '#FAF7F2',
            'teal' => '#0F766E', 'indigo' => '#4338CA',
        ];
        $foundHex = null;
        if (preg_match('/#[0-9a-fA-F]{6}/', $prompt, $hm)) {
            $foundHex = strtoupper($hm[0]);
        } else {
            foreach ($colorMap as $word => $hex) {
                if (str_contains($low, $word)) {
                    $foundHex = $hex;
                    break;
                }
            }
        }

        $styleArgs = ['sectionId' => $targetSec, 'elementKind' => $elementKind ?? 'button'];
        $hasStylePatch = false;

        if ($foundHex !== null) {
            if ($elementKind === 'button' || $elementKind === 'section' || str_contains($low, 'ব্যাকগ্রাউন্ড') || str_contains($low, 'background')) {
                $styleArgs['elementKind'] = $elementKind ?? (str_contains($low, 'সেকশন') || str_contains($low, 'section') ? 'section' : 'button');
                $styleArgs['backgroundColor'] = $foundHex;
                $hasStylePatch = true;
                $notes[] = 'রঙ আপডেট করা হয়েছে';
            } elseif ($elementKind === 'title' || $elementKind === 'subtitle' || $elementKind === 'promoTitle') {
                $styleArgs['elementKind'] = $elementKind;
                $styleArgs['textColor'] = $foundHex;
                $hasStylePatch = true;
                $notes[] = 'টেক্সটের রঙ পরিবর্তন করা হয়েছে';
            } else {
                $calls[] = ['name' => 'setTheme', 'args' => ['primaryColor' => $foundHex]];
                $notes[] = 'স্টোরের মূল রঙ আপডেট করা হয়েছে';
            }
        }

        if (preg_match('/(পিল|pill|রাউন্ড|round|গোল)/iu', $low)) {
            $styleArgs['elementKind'] = $elementKind ?? 'button';
            $styleArgs['borderRadius'] = 'full';
            $hasStylePatch = true;
            $notes[] = 'রাউন্ডেড পিল স্টাইল দেওয়া হয়েছে';
        } elseif (preg_match('/(চৌকো|square|sharp)/iu', $low)) {
            $styleArgs['elementKind'] = $elementKind ?? 'button';
            $styleArgs['borderRadius'] = 'none';
            $hasStylePatch = true;
            $notes[] = 'চৌকো স্টাইল দেওয়া হয়েছে';
        }

        if (preg_match('/(বড়|বড়|large|big|xl)/iu', $low)) {
            $styleArgs['elementKind'] = $elementKind ?? 'title';
            $styleArgs['fontSize'] = 'xl';
            $hasStylePatch = true;
            $notes[] = 'লেখার সাইজ বড় করা হয়েছে';
        } elseif (preg_match('/(ছোট|small)/iu', $low)) {
            $styleArgs['elementKind'] = $elementKind ?? 'title';
            $styleArgs['fontSize'] = 'sm';
            $hasStylePatch = true;
            $notes[] = 'লেখার সাইজ ছোট করা হয়েছে';
        }

        if (preg_match('/(বোল্ড|bold|bolder)/iu', $low)) {
            $styleArgs['elementKind'] = $elementKind ?? 'title';
            $styleArgs['fontWeight'] = 'extrabold';
            $hasStylePatch = true;
            $notes[] = 'লেখা আরও বোল্ড করা হয়েছে';
        }

        if ($hasStylePatch) {
            $calls[] = ['name' => 'styleElement', 'args' => $styleArgs];
        }

        // 3. Fonts
        if (preg_match('/(siliguri|শিলিগুড়ি|শিলিগুড়ি)/iu', $low)) {
            $calls[] = ['name' => 'setFont', 'args' => ['fontFamily' => 'Hind Siliguri']];
            $notes[] = 'Hind Siliguri ফন্ট সেট করা হয়েছে';
        } elseif (preg_match('/(noto|নোটো)/iu', $low)) {
            $calls[] = ['name' => 'setFont', 'args' => ['fontFamily' => 'Noto Sans Bengali']];
            $notes[] = 'Noto Sans Bengali ফন্ট সেট করা হয়েছে';
        } elseif (preg_match('/(playfair|serif|সাহিত্যিক)/iu', $low)) {
            $calls[] = ['name' => 'setFont', 'args' => ['fontFamily' => 'Playfair Display']];
            $notes[] = 'Playfair Display ফন্ট সেট করা হয়েছে';
        } elseif (preg_match('/(outfit)/iu', $low)) {
            $calls[] = ['name' => 'setFont', 'args' => ['fontFamily' => 'Outfit']];
            $notes[] = 'Outfit ফন্ট সেট করা হয়েছে';
        } elseif (preg_match('/(dm sans)/iu', $low)) {
            $calls[] = ['name' => 'setFont', 'args' => ['fontFamily' => 'DM Sans']];
            $notes[] = 'DM Sans ফন্ট সেট করা হয়েছে';
        } elseif (preg_match('/(jakarta)/iu', $low)) {
            $calls[] = ['name' => 'setFont', 'args' => ['fontFamily' => 'Plus Jakarta Sans']];
            $notes[] = 'Plus Jakarta Sans ফন্ট সেট করা হয়েছে';
        } elseif (preg_match('/(ফন্ট|font)/iu', $low)) {
            $calls[] = ['name' => 'setFont', 'args' => ['fontFamily' => 'Hind Siliguri']];
            $notes[] = 'স্টোরের ফন্ট Hind Siliguri করা হয়েছে';
        }

        // 4. Templates
        if (preg_match('/(minimal|মিনিমাল)/iu', $low)) {
            $tpl = $targetSec === 'intro' ? 'minimal' : 'minimal-list';
            $calls[] = ['name' => 'switchTemplate', 'args' => ['sectionId' => $targetSec, 'template' => $tpl]];
            $notes[] = 'Minimal টেমপ্লেট চালু করা হয়েছে';
        } elseif (preg_match('/(modern|মডার্ন)/iu', $low) && $targetSec === 'intro') {
            $calls[] = ['name' => 'switchTemplate', 'args' => ['sectionId' => 'intro', 'template' => 'modern']];
            $notes[] = 'Modern হিরো টেমপ্লেট চালু করা হয়েছে';
        } elseif (preg_match('/(classic|ক্লাসিক)/iu', $low) && $targetSec === 'intro') {
            $calls[] = ['name' => 'switchTemplate', 'args' => ['sectionId' => 'intro', 'template' => 'classic']];
            $notes[] = 'Classic হিরো টেমপ্লেট চালু করা হয়েছে';
        }

        // 5. Section toggle
        if (preg_match('/(লুকাও|লুকিয়ে|লুকিয়ে|hide|বন্ধ)/iu', $low)) {
            $calls[] = ['name' => 'toggleSection', 'args' => ['sectionId' => $targetSec, 'visible' => false]];
            $notes[] = 'সেকশনটি লুকানো হয়েছে';
        } elseif (preg_match('/(দেখাও|show|চালু)/iu', $low) && ($sectionId !== null || $target !== null)) {
            $calls[] = ['name' => 'toggleSection', 'args' => ['sectionId' => $targetSec, 'visible' => true]];
            $notes[] = 'সেকশনটি দৃশ্যমান করা হয়েছে';
        }

        // 6. Section reorder
        if (preg_match('/(উপরে|upore|move up|\bup\b|top)/iu', $low)) {
            $calls[] = ['name' => 'reorderSections', 'args' => ['sectionId' => $targetSec, 'direction' => 'up']];
            $notes[] = 'সেকশনটি উপরে নেওয়া হয়েছে';
        } elseif (preg_match('/(নিচে|niche|move down|\bdown\b|bottom)/iu', $low)) {
            $calls[] = ['name' => 'reorderSections', 'args' => ['sectionId' => $targetSec, 'direction' => 'down']];
            $notes[] = 'সেকশনটি নিচে নামানো হয়েছে';
        }

        // 7. Quoted text update
        if (preg_match('/["\'“‘]([^"\'”’]{2,80})["\'”’]/u', $prompt, $qm)) {
            $field = $elementKind === 'button' ? 'buttonText' : ($elementKind === 'subtitle' ? 'subtitle' : 'title');
            $isBanglaText = (bool) preg_match('/[\x{0980}-\x{09FF}]/u', $qm[1]);
            $calls[] = [
                'name' => 'updateText',
                'args' => [
                    'sectionId' => $targetSec,
                    'field' => $field,
                    'value' => trim($qm[1]),
                    'lang' => $isBanglaText ? 'bn' : 'en',
                ],
            ];
            $notes[] = 'টেক্সট আপডেট করা হয়েছে';
        }

        if ($calls === []) {
            return [
                'reply' => 'আপনার নির্দেশটি আরেকটু নির্দিষ্ট করে বলুন। যেমন: "বাটনটা লাল করো", "ফন্ট Hind Siliguri করো", "Hero Minimal করো" বা "অফার সেকশন উপরে নাও"।',
                'toolCalls' => [],
            ];
        }

        return [
            'reply' => implode(' এবং ', array_unique($notes)).'।',
            'toolCalls' => $calls,
        ];
    }

    public function command(Request $request): JsonResponse
    {
        $data = $request->validate([
            'prompt' => ['required', 'string', 'min:2', 'max:500'],
            'target_spot' => ['nullable', 'string', 'max:40'],
            'step' => ['nullable', 'string', 'max:30'],
            'business_name' => ['nullable', 'string', 'max:100'],
            'business_type' => ['nullable', 'string', 'max:40'],
            'current_design' => ['nullable', 'array'],
        ]);

        $prompt = trim((string) $data['prompt']);
        $spot = trim((string) ($data['target_spot'] ?? ''));
        $step = trim((string) ($data['step'] ?? 'editor'));
        $bizId = ShopContext::id($request);

        // Hard guardrail: inventory prices, stock & delivery rates stay strictly in Inventory/Settings
        if (preg_match('/(দাম|টাকা|৳|price|discount|ছাড়|ছাড়|স্টক|stock|ডেলিভারি চার্জ|delivery charge)/iu', $prompt)) {
            return response()->json([
                'ok' => false,
                'blocked' => true,
                'summary' => 'পণ্যের দাম, ডিসকাউন্ট, স্টক বা ডেলিভারি চার্জ এআই দিয়ে পরিবর্তন করা হয় না। এগুলো আপনার ইনভেন্টরি ও স্টোর সেটিংস থেকে সরাসরি সিঙ্ক হয়।',
            ]);
        }

        $design = is_array($data['current_design'] ?? null) ? $data['current_design'] : [];
        $currentSummary = json_encode([
            'storeName' => (string) ($data['business_name'] ?? $design['storeName'] ?? ''),
            'businessType' => (string) ($data['business_type'] ?? $design['business'] ?? ''),
            'theme' => (string) ($design['theme'] ?? 'noksha'),
            'palette' => (string) ($design['palette'] ?? 'plum'),
            'font' => (string) ($design['font'] ?? 'classic'),
            'fontSize' => (string) ($design['fontSize'] ?? 'medium'),
            'tone' => (string) ($design['tone'] ?? 'friendly'),
            'copy' => is_array($design['copy'] ?? null) ? array_intersect_key($design['copy'], array_flip(['heroTitle', 'heroText', 'offerTitle', 'aboutText'])) : [],
        ], JSON_UNESCAPED_UNICODE);

        $systemPrompt = <<<'SYS'
You are the Scalenow Bd Storefront Design AI for Bangladeshi e-commerce sellers.
Return ONLY valid JSON (no markdown fences) matching this exact structure:
{
  "summary": "Short friendly Bangla or English confirmation (1 sentence)",
  "mutations": {
    "theme": "noksha" | "focus" | "shohoj" | null,
    "palette": "plum" | "earth" | "ink" | null,
    "customColors": { "primary": "#rrggbb", "soft": "#rrggbb", "button": "#rrggbb", "bg": "#rrggbb", "ink": "#rrggbb" } | null,
    "font": "classic" | "simple" | "literary" | null,
    "fontSize": "small" | "medium" | "large" | null,
    "tone": "friendly" | "polite" | "offer" | null,
    "layout": { "cols": "2" | "3" | "4", "hero": "right" | "top" | "text" } | null,
    "copy": { "heroTitle": "max 70 chars", "heroText": "max 160 chars", "offerTitle": "max 80 chars", "aboutText": "max 280 chars" } | null,
    "styleTokens": {
      "header_bg": "#rrggbb",
      "header_text": "#rrggbb",
      "button_bg": "#rrggbb",
      "button_text": "#rrggbb",
      "button_radius": "0px" | "6px" | "10px" | "14px" | "999px",
      "card_radius": "0px" | "8px" | "14px" | "20px",
      "headline_scale": "0.9" | "1" | "1.12" | "1.25",
      "text_align": "left" | "center" | "right"
    } | null,
    "showSections": ["hero","category","product","offer","review","about","contact"] | null,
    "hideSections": ["offer","review","about","contact","category"] | null
  }
}
Rules:
- Only include fields inside "mutations" that the user actually asked to change; omit or set null for unchanged fields.
- If target_spot is "header", prefer styleTokens.header_bg / header_text or copy.heroTitle if asked about title.
- If target_spot is "headline", prefer copy.heroTitle or styleTokens.headline_scale / text_align.
- If target_spot is "button", prefer styleTokens.button_bg / button_text / button_radius or customColors.button.
- Never invent prices, discounts, stock numbers, or fake reviews.
- Match the user's language (Bangla if they wrote Bangla/Banglish, English if English) for copy and summary.
SYS;

        $userPrompt = "Selected Element Tag: ".($spot !== '' ? $spot : 'whole_store')."\n"
            ."Current Step: {$step}\n"
            ."Current Design: {$currentSummary}\n"
            ."Seller Instruction: {$prompt}";

        $source = 'fallback';
        $raw = null;

        try {
            $resp = $this->llm->generateJson(new LLMRequest(
                taskType: 'light',
                prompt: $userPrompt,
                systemPrompt: $systemPrompt,
                businessId: $bizId > 0 ? $bizId : null,
                temperature: 0.35,
                maxOutputTokens: 600,
                expectJson: true,
            ));

            if ($resp->ok && is_array($resp->json)) {
                $raw = $resp->json;
                $source = 'gemini';
            }
        } catch (\Throwable) {
            $raw = null;
        }

        if (! is_array($raw)) {
            $raw = $this->deterministicFallback($prompt, $spot);
            $source = 'fallback';
        }

        $cleanMutations = $this->sanitizeMutations(is_array($raw['mutations'] ?? null) ? $raw['mutations'] : []);
        $summary = trim(strip_tags((string) ($raw['summary'] ?? '')));

        if ($cleanMutations === []) {
            return response()->json([
                'ok' => false,
                'source' => $source,
                'summary' => $summary !== '' ? $summary : 'এই নির্দেশটি স্পষ্টভাবে বোঝা যায়নি। যেমন: "হেডারের রঙ গাঢ় বেগুনি করো", "হেডলাইন বড় করো", বা "ফন্ট সহজ করো"।',
                'mutations' => [],
            ]);
        }

        return response()->json([
            'ok' => true,
            'source' => $source,
            'summary' => $summary !== '' ? $summary : 'আপনার নির্দেশ অনুযায়ী স্টোরের ডিজাইন আপডেট করা হয়েছে।',
            'mutations' => $cleanMutations,
        ]);
    }

    /** @param array<string, mixed> $m */
    private function sanitizeMutations(array $m): array
    {
        $out = [];

        if (is_string($m['theme'] ?? null) && in_array($m['theme'], self::ALLOWED_THEMES, true)) {
            $out['theme'] = $m['theme'];
        }
        if (is_string($m['palette'] ?? null) && in_array($m['palette'], self::ALLOWED_PALETTES, true)) {
            $out['palette'] = $m['palette'];
        }
        if (is_string($m['font'] ?? null) && in_array($m['font'], self::ALLOWED_FONTS, true)) {
            $out['font'] = $m['font'];
        }
        if (is_string($m['fontSize'] ?? null) && in_array($m['fontSize'], self::ALLOWED_FONT_SIZES, true)) {
            $out['fontSize'] = $m['fontSize'];
        }
        if (is_string($m['tone'] ?? null) && in_array($m['tone'], self::ALLOWED_TONES, true)) {
            $out['tone'] = $m['tone'];
        }

        if (is_array($m['customColors'] ?? null)) {
            $colors = [];
            foreach (['primary', 'soft', 'button', 'bg', 'ink'] as $ck) {
                $val = $m['customColors'][$ck] ?? null;
                if (is_string($val) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($val))) {
                    $colors[$ck] = strtolower(trim($val));
                }
            }
            if ($colors !== []) {
                $out['customColors'] = $colors;
            }
        }

        if (is_array($m['layout'] ?? null)) {
            $lay = [];
            if (isset($m['layout']['cols']) && in_array((string) $m['layout']['cols'], self::ALLOWED_COLS, true)) {
                $lay['cols'] = (string) $m['layout']['cols'];
            }
            if (is_string($m['layout']['hero'] ?? null) && in_array($m['layout']['hero'], self::ALLOWED_HERO_LAYOUTS, true)) {
                $lay['hero'] = $m['layout']['hero'];
            }
            if ($lay !== []) {
                $out['layout'] = $lay;
            }
        }

        if (is_array($m['copy'] ?? null)) {
            $copy = [];
            $limits = ['heroTitle' => 70, 'heroText' => 160, 'offerTitle' => 80, 'aboutText' => 280];
            foreach ($limits as $k => $max) {
                if (is_string($m['copy'][$k] ?? null) && trim($m['copy'][$k]) !== '') {
                    $copy[$k] = mb_substr(trim(strip_tags($m['copy'][$k])), 0, $max);
                }
            }
            if ($copy !== []) {
                $out['copy'] = $copy;
            }
        }

        if (is_array($m['styleTokens'] ?? null)) {
            $st = [];
            foreach (['header_bg', 'header_text', 'button_bg', 'button_text'] as $hk) {
                $v = $m['styleTokens'][$hk] ?? null;
                if (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($v))) {
                    $st[$hk] = strtolower(trim($v));
                }
            }
            if (is_string($m['styleTokens']['button_radius'] ?? null) && in_array($m['styleTokens']['button_radius'], self::ALLOWED_RADII_BTN, true)) {
                $st['button_radius'] = $m['styleTokens']['button_radius'];
            }
            if (is_string($m['styleTokens']['card_radius'] ?? null) && in_array($m['styleTokens']['card_radius'], self::ALLOWED_RADII_CARD, true)) {
                $st['card_radius'] = $m['styleTokens']['card_radius'];
            }
            if (isset($m['styleTokens']['headline_scale']) && in_array((string) $m['styleTokens']['headline_scale'], self::ALLOWED_HEADLINE_SCALES, true)) {
                $st['headline_scale'] = (string) $m['styleTokens']['headline_scale'];
            }
            if (is_string($m['styleTokens']['text_align'] ?? null) && in_array($m['styleTokens']['text_align'], self::ALLOWED_ALIGNS, true)) {
                $st['text_align'] = $m['styleTokens']['text_align'];
            }
            if ($st !== []) {
                $out['styleTokens'] = $st;
            }
        }

        $validSecs = ['hero', 'category', 'product', 'offer', 'review', 'about', 'contact'];
        foreach (['showSections', 'hideSections'] as $sk) {
            if (is_array($m[$sk] ?? null)) {
                $clean = array_values(array_intersect($m[$sk], $validSecs));
                if ($clean !== []) {
                    $out[$sk] = $clean;
                }
            }
        }

        return $out;
    }

    /** Fast deterministic fallback when offline or LLM key is absent. */
    private function deterministicFallback(string $prompt, string $spot): array
    {
        $low = mb_strtolower($prompt, 'UTF-8');
        $mutations = [];
        $notes = [];

        $colorMap = [
            'বেগুনি' => '#411550', 'purple' => '#411550', 'violet' => '#5b21b6',
            'সবুজ' => '#166534', 'green' => '#166534',
            'নীল' => '#1e3a8a', 'blue' => '#1d4ed8', 'navy' => '#1e293b',
            'লাল' => '#b91c1c', 'red' => '#b91c1c', 'মেরুন' => '#7f1d1d',
            'কালো' => '#111827', 'black' => '#111827', 'ডার্ক' => '#111827', 'dark' => '#111827',
            'সাদা' => '#ffffff', 'white' => '#ffffff',
            'কমলা' => '#c2410c', 'orange' => '#ea580c',
            'গোলাপি' => '#be185d', 'pink' => '#be185d',
        ];

        $foundHex = null;
        if (preg_match('/#[0-9a-fA-F]{6}/', $prompt, $hm)) {
            $foundHex = strtolower($hm[0]);
        } else {
            foreach ($colorMap as $word => $hex) {
                if (str_contains($low, $word)) {
                    $foundHex = $hex;
                    break;
                }
            }
        }

        if ($foundHex) {
            if ($spot === 'header' || str_contains($low, 'হেডার') || str_contains($low, 'header')) {
                $mutations['styleTokens']['header_bg'] = $foundHex;
                $mutations['styleTokens']['header_text'] = $foundHex === '#ffffff' ? '#111827' : '#ffffff';
                $notes[] = 'হেডারের রঙ পরিবর্তন করা হয়েছে';
            } elseif ($spot === 'button' || str_contains($low, 'বাটন') || str_contains($low, 'button')) {
                $mutations['styleTokens']['button_bg'] = $foundHex;
                $mutations['styleTokens']['button_text'] = $foundHex === '#ffffff' ? '#111827' : '#ffffff';
                $mutations['customColors']['button'] = $foundHex;
                $notes[] = 'বাটনের রঙ পরিবর্তন করা হয়েছে';
            } else {
                $mutations['customColors']['primary'] = $foundHex;
                $mutations['customColors']['button'] = $foundHex;
                $notes[] = 'স্টোরের মূল রঙ আপডেট করা হয়েছে';
            }
        }

        if (preg_match('/(বড়|বড়|large|big)/iu', $low)) {
            if ($spot === 'headline' || str_contains($low, 'হেডলাইন') || str_contains($low, 'টাইটেল') || str_contains($low, 'headline')) {
                $mutations['styleTokens']['headline_scale'] = '1.25';
                $notes[] = 'হেডলাইন বড় করা হয়েছে';
            } else {
                $mutations['fontSize'] = 'large';
                $notes[] = 'লেখার সাইজ বড় করা হয়েছে';
            }
        } elseif (preg_match('/(ছোট|small)/iu', $low)) {
            $mutations['fontSize'] = 'small';
            $notes[] = 'লেখার সাইজ ছোট করা হয়েছে';
        }

        if (preg_match('/(গোল|round|pill)/iu', $low)) {
            $mutations['styleTokens']['button_radius'] = '999px';
            $notes[] = 'বাটন গোলাকার করা হয়েছে';
        } elseif (preg_match('/(চৌকো|square|sharp)/iu', $low)) {
            $mutations['styleTokens']['button_radius'] = '0px';
            $notes[] = 'বাটন চৌকো করা হয়েছে';
        }

        if (preg_match('/(মাঝে|center|centre)/iu', $low)) {
            $mutations['styleTokens']['text_align'] = 'center';
            $notes[] = 'লেখা মাঝখানে সাজানো হয়েছে';
        }

        if (preg_match('/(সহজ ফন্ট|simple font|clean font|সহজ)/iu', $low)) {
            $mutations['font'] = 'simple';
            $notes[] = 'সহজ আধুনিক ফন্ট সেট করা হয়েছে';
        } elseif (preg_match('/(সাহিত্যিক|literary|serif)/iu', $low)) {
            $mutations['font'] = 'literary';
            $notes[] = 'সাহিত্যিক ফন্ট সেট করা হয়েছে';
        } elseif (preg_match('/(সনাতন|classic)/iu', $low)) {
            $mutations['font'] = 'classic';
            $notes[] = 'ক্লাসিক ফন্ট সেট করা হয়েছে';
        }

        if (str_contains($low, 'focus') || str_contains($low, 'ফোকাস')) {
            $mutations['theme'] = 'focus';
            $notes[] = 'Focus থিম চালু করা হয়েছে';
        } elseif (str_contains($low, 'shohoj') || str_contains($low, 'সহজ থিম')) {
            $mutations['theme'] = 'shohoj';
            $notes[] = 'Shohoj থিম চালু করা হয়েছে';
        } elseif (str_contains($low, 'noksha') || str_contains($low, 'নকশা')) {
            $mutations['theme'] = 'noksha';
            $notes[] = 'Noksha থিম চালু করা হয়েছে';
        }

        // Direct quoted title/headline replacement: e.g. 'ঈদের কালেকশন' or "Eid Sale"
        if (preg_match('/["\'“‘]([^"\'”’]{3,65})["\'”’]/u', $prompt, $qm)) {
            $mutations['copy']['heroTitle'] = trim($qm[1]);
            $notes[] = 'হেডলাইন লেখাটি পরিবর্তন করা হয়েছে';
        }

        return [
            'summary' => $notes !== [] ? implode(' এবং ', $notes).'।' : '',
            'mutations' => $mutations,
        ];
    }
}
