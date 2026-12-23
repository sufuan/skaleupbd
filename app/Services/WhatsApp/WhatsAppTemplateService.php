<?php

namespace App\Services\WhatsApp;

use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Ai\AiAuditService;
use App\Services\Ai\SchemaGuard;
use Illuminate\Validation\ValidationException;

/**
 * Step 6 — WhatsApp Template Management service.
 *
 * - Syncs message templates from the seller's WABA via WhatsAppCloudClient.
 * - Handles Meta template status & quality webhook updates.
 * - Enforces strict rules:
 *     * Only APPROVED templates are usable.
 *     * MARKETING-category templates can NEVER be mapped to AI or order replies.
 *     * Strictly tenant-scoped by business_id.
 * - Provides safe sample-data rendering for the seller UI preview.
 */
class WhatsAppTemplateService
{
    /** @var array<string, string> */
    public const PURPOSES = [
        'order_update' => 'Order Update (General / Default)',
        'order_confirmed' => 'Order Confirmed / Processing',
        'order_shipped' => 'Order Shipped',
        'order_delivered' => 'Order Delivered',
        'order_cancelled' => 'Order Cancelled',
        'reopen_24h' => '24h Window Re-open (Utility)',
    ];

    /** @var array<string, array{label: string, sample: string}> */
    public const PARAM_SOURCES = [
        'customer_name' => ['label' => 'Customer Name (গ্রাহকের নাম)', 'sample' => 'রহিম উদ্দিন'],
        'order_number' => ['label' => 'Order / Invoice No (অর্ডার নম্বর)', 'sample' => 'OB324'],
        'order_status' => ['label' => 'Order Status (অর্ডারের অবস্থা)', 'sample' => 'Shipped'],
        'grand_total' => ['label' => 'Grand Total (মোট বিল)', 'sample' => '1185 টাকা'],
        'tracking_id' => ['label' => 'Courier Tracking / CN', 'sample' => 'CN-987654'],
        'shop_name' => ['label' => 'Shop Name (দোকানের নাম)', 'sample' => 'Demo Shop'],
        'delivery_address' => ['label' => 'Delivery Address (ঠিকানা)', 'sample' => 'Dhanmondi, Dhaka'],
        'order_link' => ['label' => 'Order Tracking Link', 'sample' => 'https://scalenowbd.com/track/OB324'],
    ];

    public function __construct(
        private readonly WhatsAppCloudClient $client,
        private readonly AiAuditService $audit,
    ) {}

    /**
     * Sync all message templates from the seller's WABA into whatsapp_templates.
     *
     * @return array{ok: bool, synced: int, approved: int, pending: int, rejected: int, error: ?string, templates: list<array<string, mixed>>}
     */
    public function syncForAccount(WhatsAppAccount $account, ?User $actor = null): array
    {
        if (! SchemaGuard::hasTable('whatsapp_templates')) {
            return ['ok' => false, 'synced' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0, 'error' => 'templates_table_missing', 'templates' => []];
        }

        $res = $this->client->fetchMessageTemplates($account);
        if (! $res['ok']) {
            return [
                'ok' => false,
                'synced' => 0,
                'approved' => 0,
                'pending' => 0,
                'rejected' => 0,
                'error' => (string) ($res['error']['message'] ?? 'Template sync failed'),
                'templates' => $this->listForBusiness((int) $account->business_id, $account),
            ];
        }

        $synced = 0;
        $approved = 0;
        $pending = 0;
        $rejected = 0;

        foreach ($res['templates'] as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $language = trim((string) ($row['language'] ?? 'en'));
            if ($name === '') {
                continue;
            }

            $category = strtoupper(trim((string) ($row['category'] ?? WhatsAppTemplate::CATEGORY_UTILITY)));
            $status = strtoupper(trim((string) ($row['status'] ?? WhatsAppTemplate::STATUS_PENDING)));
            $rejectedReason = isset($row['rejected_reason']) && trim((string) $row['rejected_reason']) !== '' && strtoupper((string) $row['rejected_reason']) !== 'NONE'
                ? trim((string) $row['rejected_reason'])
                : null;
            $qualityRaw = $row['quality_score'] ?? null;
            $quality = is_array($qualityRaw)
                ? (isset($qualityRaw['score']) ? strtoupper((string) $qualityRaw['score']) : null)
                : (is_string($qualityRaw) && trim($qualityRaw) !== '' ? strtoupper(trim($qualityRaw)) : null);

            $tpl = WhatsAppTemplate::firstOrNew([
                'whatsapp_account_id' => $account->id,
                'name' => $name,
                'language' => $language,
            ]);
            $tpl->business_id = (int) $account->business_id;
            $tpl->meta_template_id = isset($row['id']) ? (string) $row['id'] : $tpl->meta_template_id;
            $tpl->category = $category;
            $tpl->status = $status;
            $tpl->components_json = is_array($row['components'] ?? null) ? $row['components'] : ($tpl->components_json ?? []);
            $tpl->rejected_reason = $rejectedReason;
            $tpl->quality_score = $quality;
            $tpl->last_synced_at = now();

            // Hard safety rule: if Meta reclassified a template as MARKETING, immediately clear any AI/order purpose mapping!
            if ($category === WhatsAppTemplate::CATEGORY_MARKETING && $tpl->purpose !== null) {
                $tpl->purpose = null;
            }

            $tpl->save();
            $synced++;

            if ($status === WhatsAppTemplate::STATUS_APPROVED) {
                $approved++;
            } elseif ($status === WhatsAppTemplate::STATUS_REJECTED) {
                $rejected++;
            } else {
                $pending++;
            }
        }

        $this->audit->record(
            action: 'whatsapp_templates_synced',
            actor: $actor,
            businessId: (int) $account->business_id,
            meta: ['synced' => $synced, 'approved' => $approved, 'pending' => $pending, 'rejected' => $rejected],
        );

        return [
            'ok' => true,
            'synced' => $synced,
            'approved' => $approved,
            'pending' => $pending,
            'rejected' => $rejected,
            'error' => null,
            'templates' => $this->listForBusiness((int) $account->business_id, $account),
        ];
    }

    /**
     * Handle Meta `message_template_status_update` and `message_template_quality_update` webhooks.
     *
     * @param  array<string, mixed>  $value
     */
    public function handleStatusWebhook(int $businessId, WhatsAppAccount $account, array $value): ?WhatsAppTemplate
    {
        if (! SchemaGuard::hasTable('whatsapp_templates')) {
            return null;
        }

        $name = trim((string) ($value['message_template_name'] ?? ''));
        $lang = trim((string) ($value['message_template_language'] ?? 'en'));
        if ($name === '') {
            return null;
        }

        $tpl = WhatsAppTemplate::firstOrNew([
            'whatsapp_account_id' => $account->id,
            'name' => $name,
            'language' => $lang,
        ]);
        $tpl->business_id = $businessId;
        if (! empty($value['message_template_id'])) {
            $tpl->meta_template_id = (string) $value['message_template_id'];
        }
        if (! empty($value['message_template_category'])) {
            $tpl->category = strtoupper(trim((string) $value['message_template_category']));
        } elseif (! $tpl->exists) {
            $tpl->category = WhatsAppTemplate::CATEGORY_UTILITY;
        }
        if (! empty($value['event'])) {
            $tpl->status = strtoupper(trim((string) $value['event']));
        }
        if (isset($value['reason'])) {
            $r = trim((string) $value['reason']);
            $tpl->rejected_reason = ($r !== '' && strtoupper($r) !== 'NONE') ? $r : null;
        }
        if (! empty($value['new_quality_score'])) {
            $tpl->quality_score = strtoupper(trim((string) $value['new_quality_score']));
        }
        if ($tpl->isMarketing() && $tpl->purpose !== null) {
            $tpl->purpose = null;
        }
        $tpl->last_synced_at = now();
        $tpl->save();

        return $tpl;
    }

    /**
     * Map or unmap a template to a business purpose + ordered parameter list.
     * Enforces:
     *   - Strict tenant scoping ($businessId)
     *   - MARKETING category is NEVER allowed
     *   - Only APPROVED templates can be mapped
     *
     * @param  list<string>  $paramMap
     */
    public function mapPurpose(int $businessId, int $templateId, ?string $purpose, array $paramMap = [], ?User $actor = null): WhatsAppTemplate
    {
        /** @var WhatsAppTemplate $tpl */
        $tpl = WhatsAppTemplate::forBusiness($businessId)->findOrFail($templateId);

        $cleanPurpose = $purpose !== null && trim($purpose) !== '' ? trim($purpose) : null;

        if ($cleanPurpose !== null) {
            if (! array_key_exists($cleanPurpose, self::PURPOSES)) {
                throw ValidationException::withMessages(['purpose' => 'Invalid template purpose.']);
            }
            if ($tpl->isMarketing()) {
                throw ValidationException::withMessages([
                    'purpose' => 'Marketing-category templates cannot be mapped to AI or order replies.',
                ]);
            }
            if (! $tpl->isApproved()) {
                throw ValidationException::withMessages([
                    'purpose' => "Only APPROVED templates can be mapped. Current status: {$tpl->status}.",
                ]);
            }
        }

        $cleanParams = [];
        foreach ($paramMap as $p) {
            $k = trim((string) $p);
            if ($k === '') {
                continue;
            }
            if (! array_key_exists($k, self::PARAM_SOURCES)) {
                throw ValidationException::withMessages(['param_map' => "Invalid parameter source: {$k}"]);
            }
            $cleanParams[] = $k;
        }

        $expectedCount = $this->placeholderCount($tpl);
        if ($cleanPurpose !== null && $expectedCount > 0 && count($cleanParams) !== $expectedCount) {
            throw ValidationException::withMessages([
                'param_map' => "This template expects exactly {$expectedCount} parameter(s) ({{1}}..{{{$expectedCount}}}).",
            ]);
        }

        // One active template per purpose per shop: clear any other template holding this purpose.
        if ($cleanPurpose !== null) {
            WhatsAppTemplate::forBusiness($businessId)
                ->where('id', '!=', $tpl->id)
                ->where('purpose', $cleanPurpose)
                ->update(['purpose' => null]);
        }

        $tpl->purpose = $cleanPurpose;
        $tpl->param_map_json = $cleanPurpose !== null ? $cleanParams : null;
        $tpl->save();

        $this->audit->record(
            action: 'whatsapp_template_mapped',
            actor: $actor,
            businessId: $businessId,
            meta: [
                'template_id' => $tpl->id,
                'name' => $tpl->name,
                'language' => $tpl->language,
                'purpose' => $cleanPurpose,
                'param_map' => $cleanParams,
            ],
        );

        return $tpl->fresh();
    }

    /**
     * Find the usable (APPROVED + non-MARKETING) template mapped to a purpose for a shop.
     */
    public function findUsableForPurpose(int $businessId, string $purpose): ?WhatsAppTemplate
    {
        if (! SchemaGuard::hasTable('whatsapp_templates')) {
            return null;
        }

        $tpl = WhatsAppTemplate::forBusiness($businessId)
            ->where('purpose', $purpose)
            ->where('status', WhatsAppTemplate::STATUS_APPROVED)
            ->where('category', '!=', WhatsAppTemplate::CATEGORY_MARKETING)
            ->first();

        return $tpl && $tpl->isUsableForAi() ? $tpl : null;
    }

    /**
     * List templates for UI rendering (strictly scoped to $businessId).
     *
     * @return list<array<string, mixed>>
     */
    public function listForBusiness(int $businessId, ?WhatsAppAccount $account = null): array
    {
        if (! SchemaGuard::hasTable('whatsapp_templates')) {
            return [];
        }

        $q = WhatsAppTemplate::forBusiness($businessId)->orderByDesc('status')->orderBy('name');
        if ($account) {
            $q->where('whatsapp_account_id', $account->id);
        }

        return $q->get()->map(fn (WhatsAppTemplate $t) => $this->toArray($t))->values()->all();
    }

    /** @return array<string, mixed> */
    public function toArray(WhatsAppTemplate $tpl): array
    {
        $body = $this->extractBodyText($tpl);
        $count = $this->placeholderCount($tpl);

        return [
            'id' => (int) $tpl->id,
            'meta_template_id' => $tpl->meta_template_id,
            'name' => (string) $tpl->name,
            'language' => (string) $tpl->language,
            'category' => strtoupper((string) $tpl->category),
            'status' => strtoupper((string) $tpl->status),
            'is_approved' => $tpl->isApproved(),
            'is_marketing' => $tpl->isMarketing(),
            'usable' => $tpl->isUsableForAi(),
            'rejected_reason' => $tpl->rejected_reason,
            'quality_score' => $tpl->quality_score,
            'purpose' => $tpl->purpose,
            'param_map' => array_values((array) ($tpl->param_map_json ?? [])),
            'body_text' => $body,
            'placeholder_count' => $count,
            'preview' => $this->renderPreview($tpl),
            'last_synced_at' => $tpl->last_synced_at?->toDateTimeString(),
        ];
    }

    public function extractBodyText(WhatsAppTemplate $tpl): string
    {
        foreach ((array) ($tpl->components_json ?? []) as $comp) {
            if (is_array($comp) && strtoupper((string) ($comp['type'] ?? '')) === 'BODY') {
                return trim((string) ($comp['text'] ?? ''));
            }
        }

        return '';
    }

    public function placeholderCount(WhatsAppTemplate $tpl): int
    {
        $body = $this->extractBodyText($tpl);
        if ($body === '') {
            return 0;
        }
        if (preg_match_all('/\{\{(\d+)\}\}/', $body, $m)) {
            $nums = array_map('intval', $m[1]);

            return $nums !== [] ? max($nums) : 0;
        }

        return 0;
    }

    /**
     * Render a safe plain-text preview of the template using sample values.
     *
     * @param  ?list<string>  $overrideParamMap
     */
    public function renderPreview(WhatsAppTemplate $tpl, ?array $overrideParamMap = null): string
    {
        $body = $this->extractBodyText($tpl);
        if ($body === '') {
            return '';
        }
        $map = $overrideParamMap ?? (array) ($tpl->param_map_json ?? []);
        $defaults = (array) config('whatsapp.default_order_update_template.params', ['customer_name', 'order_number', 'order_status']);

        return (string) preg_replace_callback('/\{\{(\d+)\}\}/', function ($m) use ($map, $defaults) {
            $idx = max(0, ((int) $m[1]) - 1);
            $key = (string) ($map[$idx] ?? $defaults[$idx] ?? '');
            if ($key !== '' && isset(self::PARAM_SOURCES[$key])) {
                return self::PARAM_SOURCES[$key]['sample'];
            }

            return "[param {$m[1]}]";
        }, $body);
    }
}
