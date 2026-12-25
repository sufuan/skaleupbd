<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Storefront;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Gemini-powered "Ask Scalenow Bd" header assistant (POST /assistant/ask).
 *
 * Uses the same platform Gemini LLMClient used in Messaging AI, grounded in
 * the authenticated user's own shop context (strictly tenant-scoped, zero
 * secrets, zero cross-tenant leakage). Falls back to smart topic matching
 * when offline or no API key is configured.
 */
class AssistantController extends Controller
{
    public function __construct(private readonly LLMClient $llm) {}

    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'min:2', 'max:600'],
            'page' => ['nullable', 'string', 'max:120'],
        ]);

        $question = trim((string) $data['question']);
        $user = $request->user();
        $bizId = ShopContext::id($request);
        $isAdmin = (bool) ($user?->is_platform_admin) && ! ShopContext::isViewMode($request);

        $contextParts = [];
        if ($isAdmin) {
            $contextParts[] = 'User role: Platform Admin (Scalenow Bd).';
            $contextParts[] = 'Total seller shops: '.Business::count().'.';
        } elseif ($bizId > 0) {
            $shopName = (string) (Business::whereKey($bizId)->value('name') ?? 'Your Shop');
            $prodCount = Product::where('business_id', $bizId)->where('is_active', true)->count();
            $pendingOrders = Order::where('business_id', $bizId)->where('status', 'Pending')->count();
            $sf = Storefront::where('business_id', $bizId)->first();
            $sfStatus = $sf ? ($sf->isPublished() ? 'Published ('.$sf->subdomain.')' : 'Draft') : 'Not created yet';
            $contextParts[] = "User role: Shop Seller ({$shopName}).";
            $contextParts[] = "Active inventory products: {$prodCount}; Pending orders: {$pendingOrders}; Storefront: {$sfStatus}.";
        }
        if (! empty($data['page'])) {
            $contextParts[] = 'Current page URL: '.strip_tags((string) $data['page']);
        }

        $systemPrompt = <<<'SYS'
You are "Ask Scalenow Bd", the built-in AI assistant inside the Scalenow Bd social-commerce ERP for Bangladeshi sellers.
Answer concisely in 2-4 helpful sentences matching the user's language (Bangla if they ask in Bangla/Banglish, English if English).
Return ONLY valid JSON:
{
  "answer": "Helpful, step-by-step plain text answer with zero markdown symbols or emojis.",
  "links": [
    { "label": "Short button label", "href": "/valid-app-path" }
  ]
}
Allowed app paths for links:
- /dashboard (Dashboard)
- /orders (Order List)
- /pos (POS Counter)
- /delivery/ready (Ready to Ship)
- /delivery/parcels (Courier Management)
- /inventory/products (Inventory Products)
- /messages/inbox (Messages Inbox)
- /storefront (Storefront Overview)
- /storefront/setup (Create / Connect Storefront)
- /storefront/products (Storefront Products)
- /storefront/pages (Storefront Pages & Editor)
- /storefront/connect (WooCommerce & API Connect)
- /settings?group=api (Settings -> Connect Accounts: Courier, Messaging, Website, Ads, SMS)
- /settings?group=ai (Settings -> AI & Auto Reply)
- /settings?group=gateway (Settings -> Payment Gateway)
- /settings?group=business (Settings -> Business & Merchant)
- /settings?group=calls (Settings -> Templates)
- /settings?group=staff (Settings -> Staff & Roles)
Never invent URLs outside this list. Never reveal internal vendor names like Zernio to sellers.
SYS;

        $prompt = implode("\n", $contextParts)."\nUser question: {$question}";

        $allowedHrefs = [
            '/dashboard', '/orders', '/pos', '/delivery/ready', '/delivery/parcels',
            '/inventory/products', '/messages/inbox', '/storefront', '/storefront/setup',
            '/storefront/products', '/storefront/pages', '/storefront/connect',
            '/settings?group=api', '/settings?group=ai', '/settings?group=gateway',
            '/settings?group=business', '/settings?group=calls', '/settings?group=staff',
        ];

        try {
            $resp = $this->llm->generateJson(new LLMRequest(
                taskType: 'light',
                prompt: $prompt,
                systemPrompt: $systemPrompt,
                businessId: $bizId > 0 ? $bizId : null,
                temperature: 0.3,
                maxOutputTokens: 450,
                expectJson: true,
            ));

            if ($resp->ok && is_array($resp->json) && ! empty($resp->json['answer'])) {
                $links = collect((array) ($resp->json['links'] ?? []))
                    ->filter(fn ($l) => is_array($l) && in_array((string) ($l['href'] ?? ''), $allowedHrefs, true))
                    ->map(fn ($l) => [
                        'label' => mb_substr(trim(strip_tags((string) ($l['label'] ?? 'Open'))), 0, 50),
                        'href' => (string) $l['href'],
                    ])
                    ->take(3)
                    ->values()
                    ->all();

                return response()->json([
                    'ok' => true,
                    'source' => 'gemini',
                    'answer' => trim(strip_tags((string) $resp->json['answer'])),
                    'links' => $links,
                ]);
            }
        } catch (\Throwable) {
            // Fall through to deterministic helper below
        }

        $fb = $this->fallbackAnswer($question);

        return response()->json([
            'ok' => true,
            'source' => 'fallback',
            'answer' => $fb['answer'],
            'links' => $fb['links'],
        ]);
    }

    private function fallbackAnswer(string $q): array
    {
        $low = mb_strtolower($q, 'UTF-8');

        if (preg_match('/(storefront|স্টোরফ্রন্ট|website|ওয়েবসাইট|ওয়েবসাইট|woo|woocommerce|উকমার্স|landing|ল্যান্ডিং)/iu', $low)) {
            return [
                'answer' => 'স্টোরফ্রন্ট তৈরি বা WordPress/WooCommerce কানেক্ট করতে Storefront মেনু থেকে Create Storefront অথবা Pages & Editor-এ যান। প্রোডাক্ট বাছাই করতে Storefront -> Products ব্যবহার করুন।',
                'links' => [
                    ['label' => 'Storefront Setup', 'href' => '/storefront/setup'],
                    ['label' => 'Storefront Products', 'href' => '/storefront/products'],
                    ['label' => 'Pages & Editor', 'href' => '/storefront/pages'],
                ],
            ];
        }

        if (preg_match('/(courier|কুরিয়ার|কুরিয়ার|pathao|steadfast|redx|delivery|ডেলিভারি)/iu', $low)) {
            return [
                'answer' => 'কুরিয়ার কানেক্ট করতে Settings -> Connect Accounts -> Courier ট্যাবে গিয়ে Pathao, Steadfast বা RedX অ্যাকাউন্ট সেভ করুন। অর্ডার অ্যাপ্রুভ হলে Delivery -> Ready to Ship থেকে এক ক্লিকে কুরিয়ারে পাঠানো যাবে।',
                'links' => [
                    ['label' => 'Courier Settings', 'href' => '/settings?group=api'],
                    ['label' => 'Ready to Ship', 'href' => '/delivery/ready'],
                ],
            ];
        }

        if (preg_match('/(whatsapp|messenger|মেসেঞ্জার|হোয়াটসঅ্যাপ|হোয়াটসঅ্যাপ|ai|এআই|reply|রিপ্লাই)/iu', $low)) {
            return [
                'answer' => 'মেসেঞ্জার বা হোয়াটসঅ্যাপ যুক্ত করতে Settings -> Connect Accounts -> Messaging ট্যাবে যান। আর AI অটো রিপ্লাই, দরদাম (Negotiation) ও পলিসি সাজাতে Settings -> AI & Auto Reply খুলুন।',
                'links' => [
                    ['label' => 'Messaging Channels', 'href' => '/settings?group=api'],
                    ['label' => 'AI & Auto Reply', 'href' => '/settings?group=ai'],
                    ['label' => 'Messages Inbox', 'href' => '/messages/inbox'],
                ],
            ];
        }

        if (preg_match('/(product|প্রোডাক্ট|stock|স্টক|inventory|ইনভেন্টরি)/iu', $low)) {
            return [
                'answer' => 'নতুন প্রোডাক্ট যোগ করতে Inventory -> Products-এ যান। ইনভেন্টরিতে যোগ করা সব সক্রিয় প্রোডাক্ট স্বয়ংক্রিয়ভাবে আপনার Storefront -> Products তালিকায় চলে আসবে এবং সেখান থেকে ক্যাটাগরি ও দৃশ্যমানতা নিয়ন্ত্রণ করতে পারবেন।',
                'links' => [
                    ['label' => 'Inventory Products', 'href' => '/inventory/products'],
                    ['label' => 'Storefront Products', 'href' => '/storefront/products'],
                ],
            ];
        }

        if (preg_match('/(payment|পেমেন্ট|bkash|বিকাশ|nagad|নগদ|pos|বাকি|due)/iu', $low)) {
            return [
                'answer' => 'বিকাশ, নগদ, রকেট বা অনলাইন গেটওয়ে সেট করতে Settings -> Payment Gateway-এ যান। আর কাউন্টার সেল ও বাকি (Due) হিসাবের জন্য POS মেনু ব্যবহার করুন।',
                'links' => [
                    ['label' => 'Payment Gateway', 'href' => '/settings?group=gateway'],
                    ['label' => 'POS Counter', 'href' => '/pos'],
                ],
            ];
        }

        return [
            'answer' => 'আমি Scalenow Bd অ্যাসিস্ট্যান্ট। আপনি স্টোরফ্রন্ট তৈরি, প্রোডাক্ট যোগ, কুরিয়ার কানেকশন, হোয়াটসঅ্যাপ/মেসেঞ্জার AI রিপ্লাই বা অর্ডার ম্যানেজমেন্ট নিয়ে যেকোনো প্রশ্ন বাংলায় বা ইংরেজিতে করতে পারেন।',
            'links' => [
                ['label' => 'Storefront Overview', 'href' => '/storefront'],
                ['label' => 'Order List', 'href' => '/orders'],
                ['label' => 'Connect Accounts', 'href' => '/settings?group=api'],
            ],
        ];
    }
}
