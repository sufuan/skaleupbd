<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\ComboComponent;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\StockLedger;
use App\Models\WarrantyClaim;
use App\Support\CsvSafe;
use App\Support\DhakaTime;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

class InventoryController extends Controller
{
    public function __construct(private StockService $stock, private readonly \App\Services\SettingsService $settings) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /**
     * The one sellable-stock figure, identical to the order pickers
     * (OrderController::catalogue): a product with variants sells from
     * its variants' own pools, so its figure is the sum of the
     * variants' available; anything else is Product::available()
     * (combo = what its components can still make, else own stock
     * minus reservations). Round 3 fix batch: the Products list used
     * the product row's own stock_qty for this, so combos and variant
     * products showed 0 next to a correct derived Available.
     */
    private function available(Product $p): int
    {
        $variants = $p->activeVariants();
        if ($variants->isNotEmpty()) {
            return (int) $variants->sum(fn ($v) => $v->available());
        }

        return $p->available();
    }

    private function productRow(Product $p): array
    {
        $variants = $p->activeVariants();
        $hasVariants = $variants->isNotEmpty();

        return [
            'id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'barcode' => $p->barcode,
            'price' => $p->price,
            'cost' => $p->cost,
            'original_price' => $p->original_price,
            'offer_price' => $p->offer_price,
            'offer_starts_at' => $p->offer_starts_at?->format('Y-m-d'),
            'offer_ends_at' => $p->offer_ends_at?->format('Y-m-d'),
            'aliases' => $p->aliases,
            'max_discount_pct' => $p->max_discount_pct,
            'ai_score' => $p->aiReadiness()['score'],
            'ai_missing' => $p->aiReadiness()['missing'],
            'stock_qty' => $p->stock_qty,
            // For a variant product the reservations live on the
            // variants, so the row reports their sum (its own
            // reserved_qty row is always 0 and read as "nothing is
            // reserved" next to a derived Available).
            'reserved_qty' => $hasVariants ? (int) $variants->sum('reserved_qty') : $p->reserved_qty,
            'available' => $this->available($p),
            'has_variants' => $hasVariants,
            'is_active' => (bool) $p->is_active,
            'manage_stock' => (bool) $p->manage_stock,
            'alert_qty' => $p->alert_qty,
            'featured' => (bool) $p->featured,
            'type' => $p->type,
            'image' => $p->imageUrl(),
            'gallery' => $p->gallery ?? [],
            'category_id' => $p->category_id,
            'brand_id' => $p->brand_id,
            'supplier_id' => $p->supplier_id,
            'weight' => $p->weight,
            'weight_unit' => $p->weight_unit,
            'short_description' => $p->short_description,
            'long_description' => $p->long_description,
            'ai_specs' => is_array($p->ai_specs) ? $p->ai_specs : null,
            'sale_type' => $p->sale_type ?? 'single',
            'unit_label' => $p->unit_label ?? 'পিস',
            'units_per_pack' => isset($p->units_per_pack) ? (float) $p->units_per_pack : 1,
            'min_order_qty' => isset($p->min_order_qty) ? (float) $p->min_order_qty : 1,
            'qty_step' => isset($p->qty_step) ? (float) $p->qty_step : 1,
            'stock_unit_mode' => $p->stock_unit_mode ?? 'pack',
            'allow_mix_variants' => (bool) ($p->allow_mix_variants ?? false),
            'volume_discounts' => is_array($p->volume_discounts) ? $p->volume_discounts : [],
            'ai_pack_meta' => is_array($p->ai_pack_meta) ? $p->ai_pack_meta : null,
            'shipping_note' => $p->shipping_note,
            'admin_note' => $p->admin_note,
            'warranty_policy' => $p->warranty_policy,
            'warranty_coverage' => $p->warranty_coverage,
        ];
    }

    // ---------------- Dashboard (Overview / Low Stock / Warehouse Lookup / Smart Restock) ----------------

    public function dashboard(Request $request)
    {
        $biz = $this->biz($request);
        $products = Product::where('business_id', $biz)->get();
        // Health/restock describe the ACTIVE catalogue - the same set
        // the Products header totals use (Hunt G-5). Counting inactive
        // rows here made Total Products disagree between the two pages
        // and suggested restocking products the seller had switched
        // off. allProducts below stays complete (lookup / reconcile).
        $active = $products->where('is_active', true)->values();
        $low = $active->filter(fn ($p) => $this->available($p) > 0 && $this->available($p) <= $p->alert_qty)->values();
        $out = $active->filter(fn ($p) => $this->available($p) === 0)->values();
        $negative = $active->filter(fn ($p) => $this->available($p) < 0)->values();
        $healthy = $active->filter(fn ($p) => $this->available($p) > $p->alert_qty)->values();

        $since = now()->subDays(7);
        $moves = StockLedger::where('business_id', $biz)->where('created_at', '>=', $since);
        $sold = (clone $moves)->where('type', 'ship_out')->sum('qty');
        // "Units Purchased" is purchases (Purchase Receive + Quick
        // Stock, both referenced PUR-<id>) - every adjust_in counted
        // opening stock and manual corrections as buying.
        $purchased = (clone $moves)->where('type', 'adjust_in')->where('reference', 'like', 'PUR-%')->sum('qty');
        $returns = (clone $moves)->where('type', 'return_in')->sum('qty');
        $moveCount = (clone $moves)->count();
        // Net is the real signed change: transfers move units between
        // own branches (net zero) and reserves are holds, not movements.
        $net = (int) (clone $moves)->whereIn('type', ['adjust_in', 'return_in'])->sum('qty')
            - (int) (clone $moves)->whereIn('type', ['ship_out', 'adjust_out', 'damage'])->sum('qty');

        $attention = [];
        foreach ($out as $p) {
            $attention[] = ['kind' => 'out', 'text' => __(':product is out of stock', ['product' => $p->name]), 'product_id' => $p->id];
        }
        foreach ($negative as $p) {
            $attention[] = ['kind' => 'negative', 'text' => __(':product has negative stock (:count)', ['product' => $p->name, 'count' => $this->available($p)]), 'product_id' => $p->id];
        }
        foreach ($low as $p) {
            $attention[] = ['kind' => 'low', 'text' => __(':product is low - only :count left', ['product' => $p->name, 'count' => $this->available($p)]), 'product_id' => $p->id];
        }
        $overdue = WarrantyClaim::where('business_id', $biz)
            ->whereNotIn('status', ['closed', 'rejected', 'cancelled'])
            ->whereNotNull('due_date')->where('due_date', '<', DhakaTime::today())->count();
        if ($overdue > 0) {
            $attention[] = ['kind' => 'warranty', 'text' => __(':count warranty claim(s) overdue', ['count' => $overdue]), 'product_id' => null];
        }

        // Smart Restock: 30-day sales velocity per product
        $sold30 = StockLedger::where('business_id', $biz)->where('type', 'ship_out')
            ->where('created_at', '>=', now()->subDays(30))
            ->select('product_id', DB::raw('SUM(qty) as total'))->groupBy('product_id')
            ->pluck('total', 'product_id');
        $restock = $active->map(function ($p) use ($sold30) {
            $s = (int) ($sold30[$p->id] ?? 0);
            return [
                'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku,
                'available' => $this->available($p), 'alert_qty' => $p->alert_qty,
                'sold_30d' => $s,
                'speed' => $s >= 20 ? 'Fast Moving' : ($s > 0 ? 'Slow Moving' : 'No Sales'),
                'suggested' => max(0, ($p->alert_qty * 2) - $this->available($p)),
            ];
        })->sortByDesc('sold_30d')->values();

        $branches = Branch::where('business_id', $biz)->where('is_active', true)->get();
        $branchStockEnabled = (bool) $this->settings->bizGet($biz, "inventory.{$biz}.branch_stock_enabled", 'inventory.branch_stock_enabled', false);
        if ($branchStockEnabled) {
            $branchStock = BranchStock::where('business_id', $biz)->get()
                ->groupBy('branch_id')
                ->map(fn ($rows) => $rows->map(fn ($r) => ['product_id' => $r->product_id, 'qty' => $r->qty])->values());
        } else {
            // Same OFF derivation as the Branches page (Hunt G-3): the
            // stored rows are inert leftovers, so the warehouse lookup
            // must not present them - the whole pool sits on the
            // default branch, everywhere else honestly zero.
            $defaultBranchId = $this->stock->defaultBranchId($biz);
            $branchStock = $defaultBranchId
                ? collect([$defaultBranchId => $products->map(fn ($prod) => ['product_id' => $prod->id, 'qty' => (int) $prod->stock_qty])->values()])
                : collect();
        }

        return Inertia::render('Inventory/Dashboard', [
            'health' => [
                'total' => $active->count(),
                'healthy' => $healthy->count(),
                'low' => $low->count(),
                'out' => $out->count(),
                'negative' => $negative->count(),
            ],
            'movement' => [
                'sold' => (int) $sold,
                'purchased' => (int) $purchased,
                'returns' => (int) $returns,
                'net' => $net,
                'count' => (int) $moveCount,
            ],
            'attention' => $attention,
            'lowStock' => $low->map(fn ($p) => $this->productRow($p))->values(),
            'outStock' => $out->map(fn ($p) => $this->productRow($p))->values(),
            'allProducts' => $products->map(fn ($p) => $this->productRow($p))->values(),
            'restock' => $restock,
            'branches' => $branches,
            'branchStock' => $branchStock,
            'branchStockEnabled' => $branchStockEnabled,
            'categories' => ProductCategory::where('business_id', $biz)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    // ---------------- Products ----------------

    public function products(Request $request)
    {
        $biz = $this->biz($request);
        $q = Product::where('business_id', $biz);
        if ($s = $request->query('search')) {
            // Name, SKU and barcode - the three the page itself filters
            // on. Barcode was missing here, so typing/scanning one made
            // the server return nothing before the page could match it.
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")->orWhere('barcode', 'like', "%{$s}%"));
        }
        $products = $q->orderBy('name')->paginate(20)->withQueryString();

        $all = Product::where('business_id', $biz)->get();
        $categories = ProductCategory::where('business_id', $biz)->orderBy('name')->get();
        $brands = ProductBrand::where('business_id', $biz)->orderBy('name')->get();

        $combos = $all->where('type', 'combo')->map(function ($p) {
            $comps = ComboComponent::where('combo_product_id', $p->id)->get()
                ->map(fn ($c) => ['product_id' => $c->component_product_id, 'qty' => $c->qty]);
            return array_merge($this->productRow($p), ['components' => $comps]);
        })->values();

        $variantRows = ProductVariant::where('business_id', $biz)->get()->groupBy('product_id');
        $variants = $variantRows
            ->map(fn ($rows) => $rows->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'sku' => $v->sku, 'price' => $v->price, 'cost' => $v->cost, 'stock_qty' => $v->stock_qty, 'reserved_qty' => $v->reserved_qty])->values());

        // Header stock/value are PHYSICAL units (Products CRUD gate
        // 2026-12-20): a variant product's units live in its variants'
        // pools (its own row is 0 by design, so summing the row read
        // "0 stock, 0 taka" over a fully stocked variant catalogue),
        // and a combo adds nothing of its own - its units ARE the
        // components, already counted on their own rows.
        $physical = function (Product $p) use ($variantRows): array {
            if ($p->type === 'combo') {
                return [0, 0.0, 0.0];
            }
            $rows = $variantRows->get($p->id);
            if ($rows && $rows->isNotEmpty()) {
                return [
                    (int) $rows->sum('stock_qty'),
                    (float) $rows->sum(fn ($v) => $v->stock_qty * (float) ($v->price ?? $p->price)),
                    (float) $rows->sum(fn ($v) => $v->stock_qty * (float) ($v->cost ?? $p->cost)),
                ];
            }

            return [(int) $p->stock_qty, $p->stock_qty * (float) $p->price, $p->stock_qty * (float) $p->cost];
        };
        $activeTotals = $all->where('is_active', true)->map($physical);

        return Inertia::render('Inventory/Products', [
            'products' => $products->through(fn ($p) => $this->productRow($p)),
            // Header totals describe the ACTIVE catalogue - the same set
            // the order/purchase pickers and the storefront use (Hunt
            // G-5). Inactive products stay listed and managed below, but
            // their stock must not inflate the totals a seller acts on.
            'summary' => [
                'products' => $all->where('is_active', true)->count(),
                'categories' => $categories->count(),
                'total_stock' => (int) $activeTotals->sum(0),
                'est_value' => $activeTotals->sum(2),
                'sell_value' => $activeTotals->sum(1),
                'cost_value' => $activeTotals->sum(2),
                'out_of_stock' => $all->where('is_active', true)->filter(fn ($p) => $this->available($p) <= 0)->count(),
            ],
            'inactive' => $all->where('is_active', false)->map(fn ($p) => $this->productRow($p))->values(),
            'combos' => $combos,
            'wraps' => $all->where('type', 'wrap')->map(fn ($p) => $this->productRow($p))->values(),
            'variants' => $variants,
            'categories' => $categories,
            'brands' => $brands,
            'suppliers' => \App\Models\Supplier::where('business_id', $biz)->orderBy('name')->get(['id', 'name', 'phone']),
            // Full catalogue (id/name/sku) for the Edit form's combo
            // components picker - the paginated table rows are not all
            // products, and the picker must offer every one of them.
            // has_variants rides along (Y1-F2): the picker leaves
            // variant products out - they can never be components.
            'allProducts' => $all->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'has_variants' => $variants->has($p->id)])->values(),
            'filters' => ['search' => $request->query('search', '')],
        ]);
    }

    public function createProduct(Request $request)
    {
        $biz = $this->biz($request);
        // Y1-F2: the combo component picker needs to know which
        // products carry variants so it can leave them out.
        $variantProductIds = ProductVariant::where('business_id', $biz)->distinct()->pluck('product_id')->all();

        return Inertia::render('Inventory/AddProduct', [
            'categories' => ProductCategory::where('business_id', $biz)->orderBy('name')->get(),
            'brands' => ProductBrand::where('business_id', $biz)->orderBy('name')->get(),
            'suppliers' => \App\Models\Supplier::where('business_id', $biz)->orderBy('name')->get(['id', 'name', 'phone']),
            'allProducts' => Product::where('business_id', $biz)->orderBy('name')->get(['id', 'name', 'sku'])
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'has_variants' => in_array($p->id, $variantProductIds, true)]),
            // The shop IN SCOPE, not the signed-in user: in view-as the
            // admin has no business of his own and this read null.
            'businessName' => \App\Models\Business::find($biz)?->name,
        ]);
    }

    private function productData(Request $request, ?Product $ignore = null): array
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:120'],
            'barcode' => ['nullable', 'string', 'max:120'],
            'price' => ['required', 'numeric', 'min:0'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'original_price' => ['nullable', 'numeric', 'min:0'],
            'offer_price' => ['nullable', 'numeric', 'min:0'],
            'offer_starts_at' => ['nullable', 'date'],
            'offer_ends_at' => ['nullable', 'date'],
            'aliases' => ['nullable', 'string', 'max:500'],
            'max_discount_pct' => ['nullable', 'integer', 'min:0', 'max:90'],
            'stock_qty' => ['nullable', 'integer', 'min:0'],
            'alert_qty' => ['nullable', 'integer', 'min:0'],
            'manage_stock' => ['boolean'],
            'featured' => ['boolean'],
            'is_active' => ['boolean'],
            'type' => ['nullable', 'string', 'in:single,combo,wrap'],
            // Scoped to the caller's own shop (Hunt W W10): a bare
            // integer let a form store another shop's category/brand,
            // leaving a dangling reference that renders blank.
            'category_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')->where('business_id', $biz)],
            'brand_id' => ['nullable', 'integer', Rule::exists('product_brands', 'id')->where('business_id', $biz)],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('business_id', $biz)],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'weight_unit' => ['nullable', 'string', 'in:kg,g'],
            'short_description' => ['nullable', 'string'],
            'long_description' => ['nullable', 'string'],
            'ai_specs' => ['nullable', 'array'],
            'ai_specs.fabric' => ['nullable', 'string', 'max:160'],
            'ai_specs.width' => ['nullable', 'string', 'max:80'],
            'ai_specs.yards' => ['nullable', 'string', 'max:80'],
            'ai_specs.colors' => ['nullable', 'string', 'max:200'],
            'ai_specs.designs' => ['nullable', 'string', 'max:200'],
            'ai_specs.color_fastness' => ['nullable', 'string', 'max:160'],
            'ai_specs.extra_notes' => ['nullable', 'string', 'max:300'],
            'sale_type' => ['nullable', 'string', 'in:single,pack,combo,set,weight,length,volume'],
            'unit_label' => ['nullable', 'string', 'max:30'],
            'units_per_pack' => ['nullable', 'numeric', 'min:0.01', 'max:10000'],
            'min_order_qty' => ['nullable', 'numeric', 'min:0.01', 'max:10000'],
            'qty_step' => ['nullable', 'numeric', 'min:0.01', 'max:10000'],
            'stock_unit_mode' => ['nullable', 'string', 'in:pack,piece'],
            'allow_mix_variants' => ['nullable', 'boolean'],
            'volume_discounts' => ['nullable', 'array', 'max:10'],
            'volume_discounts.*.min_qty' => ['required_with:volume_discounts', 'numeric', 'min:1'],
            'volume_discounts.*.price' => ['nullable', 'numeric', 'min:0'],
            'volume_discounts.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:90'],
            'confirm_ai_pack' => ['nullable', 'boolean'],
            'shipping_note' => ['nullable', 'string'],
            'admin_note' => ['nullable', 'string'],
            'warranty_policy' => ['nullable', 'string', 'max:255'],
            'warranty_coverage' => ['nullable', 'string', 'max:255'],
            'gallery' => ['nullable', 'array'],
            'gallery.*' => ['nullable', 'string', 'max:1024'],
            'gallery_files' => ['nullable', 'array', 'max:10'],
            'gallery_files.*' => ['file', 'image', 'mimes:jpeg,png,webp,gif', 'max:5120'],
            'image_url' => ['nullable', 'string', 'max:1024'],
            // The uploaded photo itself (Hunt Y4 F4): the form promises
            // "PNG, JPG up to 5MB" and the server now enforces it -
            // a real image by content (jpeg/png/webp/gif; SVG and
            // every other file kind refused), max 5120 KB. The 'file'
            // rule also fails an upload PHP's own ini limit rejected,
            // so an oversize photo can no longer "succeed" while the
            // old image silently stays.
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,png,webp,gif', 'max:5120'],
        ]);
        // These columns are NOT NULL in the schema: an emptied form field
        // arrives as null and must fall back to the column default instead
        // of failing the insert/update with a constraint error.
        foreach (['cost' => 0, 'alert_qty' => 5, 'type' => 'single', 'weight_unit' => 'kg'] as $field => $fallback) {
            if (array_key_exists($field, $data) && ($data[$field] === null || $data[$field] === '')) {
                $data[$field] = $fallback;
            }
        }
        $v2Cols = ['sale_type', 'unit_label', 'units_per_pack', 'min_order_qty', 'qty_step', 'stock_unit_mode', 'allow_mix_variants', 'volume_discounts'];
        foreach ($v2Cols as $col) {
            if (array_key_exists($col, $data) && ! \App\Services\Ai\SchemaGuard::hasColumn('products', $col)) {
                unset($data[$col]);
            }
        }
        foreach (['sale_type' => 'single', 'unit_label' => 'পিস', 'units_per_pack' => 1, 'min_order_qty' => 1, 'qty_step' => 1, 'stock_unit_mode' => 'pack'] as $f => $def) {
            if (array_key_exists($f, $data) && ($data[$f] === null || $data[$f] === '')) {
                $data[$f] = $def;
            }
        }
        $confirmAiPack = ! empty($data['confirm_ai_pack']);
        unset($data['confirm_ai_pack']);
        if ($confirmAiPack && \App\Services\Ai\SchemaGuard::hasColumn('products', 'ai_pack_meta')) {
            $existingMeta = is_array($ignore?->ai_pack_meta) ? $ignore->ai_pack_meta : [];
            $existingMeta['confirmed'] = true;
            $data['ai_pack_meta'] = $existingMeta;
        }
        if (array_key_exists('ai_specs', $data)) {
            if (! \App\Services\Ai\SchemaGuard::hasColumn('products', 'ai_specs')) {
                unset($data['ai_specs']);
            } elseif (is_array($data['ai_specs'])) {
                $cleanSpecs = array_filter(
                    array_map(fn ($v) => trim((string) ($v ?? '')), $data['ai_specs']),
                    fn ($v) => $v !== ''
                );
                $data['ai_specs'] = $cleanSpecs !== [] ? $cleanSpecs : null;
            }
        }
        // Every refusal below runs BEFORE the photo is stored
        // (Products CRUD gate 2026-12-20): a duplicate barcode used to
        // orphan the just-uploaded file on disk forever.
        //
        // SKU: trimmed; a blank box auto-generates on create and keeps
        // the current code on edit (the column is NOT NULL - a blanked
        // edit crashed). One SKU per shop is a plain validation error,
        // never the (business_id, sku) unique constraint as a 500 -
        // the form's own random SN-#### generator makes a collision a
        // real seller path.
        $data['sku'] = isset($data['sku']) ? (trim((string) $data['sku']) ?: null) : null;
        if ($data['sku'] === null && $ignore) {
            unset($data['sku']);
        } elseif ($data['sku'] !== null) {
            $dupeSku = Product::where('business_id', $biz)
                ->where('sku', $data['sku'])
                ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore->id))
                ->exists();
            if ($dupeSku) {
                throw ValidationException::withMessages([
                    'sku' => [__('Another product in your shop already uses this Product Code (SKU). Please use a different one.')],
                ]);
            }
        }

        // Barcode (POS scanning): trimmed, blank means none. One code
        // can only point at ONE product in a shop - a duplicate would
        // make a counter scan ambiguous, so it is refused here.
        $data['barcode'] = isset($data['barcode']) ? (trim((string) $data['barcode']) ?: null) : null;
        if ($data['barcode'] !== null) {
            $dupe = Product::where('business_id', $biz)
                ->where('barcode', $data['barcode'])
                ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore->id))
                ->exists();
            if ($dupe) {
                throw ValidationException::withMessages([
                    'barcode' => [__('Another product in your shop already uses this barcode.')],
                ]);
            }
        }

        // A reversed offer window saved silently and the campaign
        // price simply never ran, with nothing telling the seller why.
        if (! empty($data['offer_starts_at']) && ! empty($data['offer_ends_at'])
            && $data['offer_ends_at'] < $data['offer_starts_at']) {
            throw ValidationException::withMessages([
                'offer_ends_at' => [__('The offer end date cannot be before the offer start date.')],
            ]);
        }

        // Gallery: keep valid saved links/paths AND store newly uploaded gallery_files[]
        // on the public disk so Extra Gallery Photos (Original Product Photos) persist cleanly.
        $cleanGallery = collect((array) ($data['gallery'] ?? ($ignore?->gallery ?? [])))
            ->map(fn ($g) => trim((string) $g))
            ->filter(fn ($g) => $g !== ''
                && ! str_starts_with(strtolower($g), 'blob:')
                && ! str_starts_with(strtolower($g), 'data:')
                && ! str_starts_with(strtolower($g), 'javascript:'))
            ->values();

        unset($data['gallery_files']);
        $uploadedGalleryFiles = $request->file('gallery_files');
        if (is_array($uploadedGalleryFiles) && $uploadedGalleryFiles !== []) {
            foreach ($uploadedGalleryFiles as $gf) {
                if ($gf && $gf->isValid()) {
                    $cleanGallery->push($gf->store('products', 'public'));
                }
            }
            $data['gallery'] = $cleanGallery->unique()->values()->all();
        } elseif (array_key_exists('gallery', $data)) {
            $data['gallery'] = $cleanGallery->unique()->values()->all();
        }

        // The validated UploadedFile itself never reaches the model -
        // only the stored path (or an explicit removal) may.
        unset($data['image']);
        if ($request->hasFile('image')) {
            $data['image'] = $request->file('image')->store('products', 'public');
        } elseif (! empty($data['image_url'])) {
            $url = trim((string) $data['image_url']);
            // Security: image_url may only store an external http(s) URL, never
            // an arbitrary local disk path (which could point at another shop's
            // logo/attachment and trigger deletion when this product is removed).
            if (preg_match('#^https?://#i', $url)) {
                $data['image'] = $url;
            }
        } elseif ($request->boolean('remove_image')) {
            // Remove control on the edit form (Hunt Y4 F6): back to
            // the "No image" state instead of only ever covering the
            // photo with another one.
            $data['image'] = null;
        }
        unset($data['image_url']);

        return $data;
    }

    /**
     * Delete a product image file from the public disk once nothing
     * references it any more (Hunt Y4 F5): replaced and deleted
     * products used to orphan every old file forever. Only local
     * stored paths are touched - an external image URL is not ours
     * to delete - and a path another product still references (a
     * product copy shares the original's file) is kept.
     */
    private function deleteStoredProductImage(?string $path, ?int $exceptProductId = null): void
    {
        if (! $path || ! preg_match('#^products/[A-Za-z0-9._-]+$#', $path)) {
            return;
        }
        $stillUsed = Product::where('image', $path)
            ->when($exceptProductId, fn ($q) => $q->where('id', '!=', $exceptProductId))
            ->exists();
        if (! $stillUsed) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($path);
        }
    }

    /** Combo components must be the caller's own products (Hunt W W10): a foreign component id stored a recipe that could never sell. */
    private function validateComponents(Request $request, int $biz, bool $requireComponent = false): void
    {
        $request->validate([
            'components' => ['nullable', 'array'],
            'components.*.product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('business_id', $biz)],
            'components.*.qty' => ['nullable', 'integer', 'min:1'],
        ]);
        // Z4-L1: a combo saved with NO component selected went through
        // silently and could only be discovered later, on the Combo
        // tab ("No components yet"). A combo IS its recipe - refuse
        // the save until at least one component row names a product.
        if ($requireComponent) {
            $hasComponent = collect((array) $request->input('components', []))
                ->contains(fn ($c) => ! empty($c['product_id']));
            if (! $hasComponent) {
                throw ValidationException::withMessages([
                    'components' => __('A combo product needs at least one component. Please add a component product.'),
                ]);
            }
        }
        // Y1-F2: a variant product can never be a combo component. The
        // combo sells whole units, but a variant product's own pool is
        // empty by design - its stock lives in the variants' pools -
        // so the combo read "Out of stock" forever and every intake
        // refused it, with no explanation anywhere. Refuse the save
        // outright, on both the create and the update path.
        $componentIds = collect((array) $request->input('components', []))
            ->pluck('product_id')->filter()->unique()->values();
        if ($componentIds->isNotEmpty()) {
            $variantProductIds = ProductVariant::where('business_id', $biz)
                ->whereIn('product_id', $componentIds)->pluck('product_id')->unique();
            if ($variantProductIds->isNotEmpty()) {
                $names = Product::whereIn('id', $variantProductIds)->pluck('name')->implode(', ');
                throw ValidationException::withMessages([
                    'components' => __('Combo components cannot be products with variants (:names). Please pick a plain product as the component.', ['names' => $names]),
                ]);
            }
        }
    }

    public function storeProduct(Request $request)
    {
        $biz = $this->biz($request);
        $this->validateComponents($request, $biz, $request->input('type') === 'combo');
        // Variant rows are validated BEFORE productData() stores the
        // photo, so a refused create orphans no file (CRUD gate).
        // Defect A: the variant rows used to be read RAW from the
        // request further down - a negative stock_qty sailed straight
        // into the insert (the live -28 / -26 rows; every other layer
        // was verified clean, this door simply had no guard, unlike
        // storeVariant). Validate the rows BEFORE anything is created,
        // with the same rules storeVariant uses, and create from the
        // validated data only. Fully blank rows are the create form's
        // untouched "+ Add Variant" placeholders - dropped first,
        // exactly as the old loop skipped nameless rows.
        $variantRows = [];
        if ($request->input('mode') === 'variants') {
            $rows = array_values(array_filter((array) $request->input('variants', []), fn ($v) => ! is_array($v) || ! (
                empty($v['name']) && empty($v['price']) && empty($v['cost'])
                && (empty($v['stock_qty']) || (int) $v['stock_qty'] === 0)
            )));
            $variantRows = Validator::make(['variants' => $rows], [
                'variants.*.name' => ['required', 'string', 'max:255'],
                'variants.*.sku' => ['nullable', 'string', 'max:120'],
                'variants.*.price' => ['nullable', 'numeric', 'min:0'],
                'variants.*.cost' => ['nullable', 'numeric', 'min:0'],
                'variants.*.stock_qty' => ['nullable', 'integer', 'min:0'],
            ])->validate()['variants'] ?? [];
        }
        if ($variantRows !== [] && $request->input('type') === 'combo') {
            // A combo sells whole units out of its components; variant
            // pools on the combo itself could never sell.
            throw ValidationException::withMessages([
                'variants' => [__('A combo product cannot have variants. Please remove the variants or change the product type.')],
            ]);
        }
        $data = $this->productData($request);
        $data['business_id'] = $biz;
        $data['sku'] = $data['sku'] ?? ('PRODUCT-AUTO-' . strtoupper(substr(uniqid(), -6)));
        $initial = (int) ($data['stock_qty'] ?? 0);
        $data['stock_qty'] = 0;
        $product = Product::create($data);
        if ($initial !== 0) {
            $this->stock->adjust($product, $initial, 'Initial Stock', 'Opening stock on product creation', $request->user());
            $product->refresh();
        }
        // opening stock sits in the default branch when branch stock is used
        $defaultBranch = Branch::where('business_id', $biz)->where('is_active', true)->orderBy('id')->first();
        if ($defaultBranch && $product->stock_qty > 0) {
            BranchStock::updateOrCreate(
                ['branch_id' => $defaultBranch->id, 'product_id' => $product->id],
                ['business_id' => $biz, 'qty' => $product->stock_qty]
            );
        }
        foreach ($variantRows as $v) {
            ProductVariant::create(['business_id' => $biz, 'product_id' => $product->id,
                'name' => $v['name'], 'sku' => $v['sku'] ?? null, 'price' => $v['price'] ?? null,
                'cost' => $v['cost'] ?? null, 'stock_qty' => (int) ($v['stock_qty'] ?? 0)]);
        }
        if ($product->type === 'combo') {
            foreach ((array) $request->input('components', []) as $c) {
                if (! empty($c['product_id']) && (int) $c['product_id'] !== $product->id) {
                    ComboComponent::create(['business_id' => $biz, 'combo_product_id' => $product->id,
                        'component_product_id' => (int) $c['product_id'], 'qty' => max(1, (int) ($c['qty'] ?? 1))]);
                }
            }
        }

        // Best-effort queued sync to any active WooCommerce store so new
        // Inventory products (image, price, details) also appear on WooCommerce.
        \App\Jobs\Integrations\PushWooProductJob::dispatchForProduct($biz, (int) $product->id, true);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => __('Product created'),
                'product' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'price' => (float) $product->price,
                    'cost' => (float) $product->cost,
                    'stock' => $product->available(),
                    'alert_qty' => (int) $product->alert_qty,
                    'supplier_id' => $product->supplier_id,
                    'image' => $product->imageUrl(),
                ],
            ], 201);
        }

        return redirect()->route('inventory.products')->with('success', __('Product created'));
    }

    /** Bulk import/export sheet columns, in template order (A..K). */
    private const PRODUCT_SHEET_COLUMNS = ['name', 'sku', 'price', 'cost', 'stock_qty', 'category', 'brand', 'alert_qty', 'description', 'image_url', 'image_name'];

    /**
     * Bulk import (xlsx / xls / csv): a row whose SKU matches an existing
     * product of this business UPDATES it, otherwise a new product is made.
     * Stock always moves through StockService::adjust (create = opening
     * stock, update = the delta to the sheet's target). Photos resolve in
     * the owner's order: image_url download, then image_name inside
     * public/import-images/, then an automatic {SKU}.jpg probe of that
     * folder (with {SKU}_1 / {SKU}_2 as gallery photos). A bad row or a
     * failed photo never aborts the file.
     */
    public function importProducts(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240']]);
        $biz = $this->biz($request);
        $user = $request->user();
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        $rows = in_array($ext, ['xlsx', 'xls'], true)
            ? $this->sheetRecords($file->getRealPath())
            : $this->csvRecords($file->getRealPath());

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $photoNotes = [];
        $catCache = [];
        $brandCache = [];
        $rowNo = 1; // the header is row 1
        foreach ($rows as $rec) {
            $rowNo++;
            $name = trim((string) ($rec['name'] ?? ''));
            if ($name === '') {
                $skipped++;
                $errors[] = "Row {$rowNo}: name is missing";
                continue;
            }
            $nums = [];
            $badField = null;
            $badNegative = false;
            foreach (['price', 'cost', 'stock_qty', 'alert_qty'] as $f) {
                $v = $rec[$f] ?? null;
                if ($v === null || trim((string) $v) === '') {
                    $nums[$f] = null;
                    continue;
                }
                $clean = str_replace([',', ' '], '', trim((string) $v));
                if (! is_numeric($clean)) {
                    $badField = $f;
                    break;
                }
                // Same minimums as the single-product form (min:0): a
                // negative price, cost, stock or alert quantity must never
                // import (Hunt G-2).
                if ($clean + 0 < 0) {
                    $badField = $f;
                    $badNegative = true;
                    break;
                }
                $nums[$f] = $clean + 0;
            }
            if ($badField !== null) {
                $skipped++;
                $errors[] = $badNegative
                    ? "Row {$rowNo}: {$badField} cannot be negative"
                    : "Row {$rowNo}: {$badField} is not a number";
                continue;
            }

            $sku = trim((string) ($rec['sku'] ?? ''));
            $desc = trim((string) ($rec['description'] ?? ''));
            $existing = $sku !== ''
                ? Product::where('business_id', $biz)->where('sku', $sku)->first()
                : null;

            // Y3-F10: a row whose SKU belongs to a VARIANT updates that
            // variant - the old products-only match created a duplicate
            // standalone product and left the real variant untouched.
            // A sku-less row named exactly like an export variant row
            // ("Product (Variant)") matches its variant too, so an
            // export-edit-reimport round-trip stays lossless even for
            // variants that carry no SKU.
            $variant = null;
            if ($existing === null && $sku !== '') {
                $variant = ProductVariant::where('business_id', $biz)->where('sku', $sku)->first();
            }
            if ($existing === null && $variant === null && $sku === ''
                && preg_match('/^(.*) \(([^()]*)\)$/', $name, $m)) {
                $parent = Product::where('business_id', $biz)->where('name', $m[1])->first();
                if ($parent) {
                    $variant = ProductVariant::where('business_id', $biz)
                        ->where('product_id', $parent->id)->where('name', $m[2])->first();
                }
            }
            if ($variant !== null) {
                if ($nums['price'] !== null) {
                    $variant->price = $nums['price'];
                }
                if ($nums['cost'] !== null) {
                    $variant->cost = $nums['cost'];
                }
                $variant->save();
                $updated++;
                if ($nums['stock_qty'] !== null) {
                    $target = (int) $nums['stock_qty'];
                    $delta = $target - (int) $variant->stock_qty;
                    if ($delta !== 0) {
                        if ($target < (int) $variant->reserved_qty) {
                            $errors[] = "Row {$rowNo}: stock not set - it would use stock that is reserved for orders";
                        } else {
                            $prev = (int) $variant->stock_qty;
                            $unitCost = (float) ($variant->cost ?? $variant->product?->cost ?? 0);
                            $variant->increment('stock_qty', $delta);
                            StockLedger::create([
                                'business_id' => $biz,
                                'product_id' => $variant->product_id,
                                'variant_id' => $variant->id,
                                'type' => $delta > 0 ? 'adjust_in' : 'adjust_out',
                                'qty' => abs($delta),
                                'prev_stock' => $prev,
                                'new_stock' => $target,
                                'unit_cost' => $unitCost,
                                'value_impact' => $delta * $unitCost,
                                'reference' => 'IMPORT',
                                'user_id' => $user->id,
                                'reason' => 'Import',
                                'note' => 'Stock set by import',
                            ]);
                        }
                    }
                }
                continue;
            }

            $catId = $this->findOrCreateNamed(ProductCategory::class, $biz, trim((string) ($rec['category'] ?? '')), $catCache);
            $brandId = $this->findOrCreateNamed(ProductBrand::class, $biz, trim((string) ($rec['brand'] ?? '')), $brandCache);

            if ($existing === null) {
                $product = Product::create([
                    'business_id' => $biz,
                    'name' => $name,
                    'sku' => $sku !== '' ? $sku : ('PRODUCT-AUTO-' . strtoupper(substr(uniqid(), -6))),
                    'price' => $nums['price'] ?? 0,
                    'cost' => $nums['cost'] ?? 0,
                    'stock_qty' => 0,
                    'alert_qty' => $nums['alert_qty'] !== null ? (int) $nums['alert_qty'] : 5,
                    'manage_stock' => true,
                    'is_active' => true,
                    'category_id' => $catId,
                    'brand_id' => $brandId,
                    'short_description' => $desc !== '' ? $desc : null,
                ]);
                $created++;
                if ($nums['stock_qty'] !== null && (int) $nums['stock_qty'] !== 0) {
                    $this->stock->adjust($product, (int) $nums['stock_qty'], 'Import', 'Opening stock from import', $user);
                    $product->refresh();
                }
            } else {
                $product = $existing;
                $fields = ['name' => $name];
                if ($nums['price'] !== null) {
                    $fields['price'] = $nums['price'];
                }
                if ($nums['cost'] !== null) {
                    $fields['cost'] = $nums['cost'];
                }
                if ($nums['alert_qty'] !== null) {
                    $fields['alert_qty'] = (int) $nums['alert_qty'];
                }
                if ($desc !== '') {
                    $fields['short_description'] = $desc;
                }
                if ($catId !== null) {
                    $fields['category_id'] = $catId;
                }
                if ($brandId !== null) {
                    $fields['brand_id'] = $brandId;
                }
                $product->update($fields);
                $updated++;
                if ($nums['stock_qty'] !== null) {
                    $delta = (int) $nums['stock_qty'] - (int) $product->stock_qty;
                    if ($delta !== 0) {
                        try {
                            $this->stock->adjust($product, $delta, 'Import', 'Stock set by import', $user);
                        } catch (\RuntimeException $e) {
                            // The stock floor (below zero / into reserved)
                            // refused this row's target: a bad row never
                            // aborts the file, so record it and move on.
                            $errors[] = "Row {$rowNo}: stock not set - " . $e->getMessage();
                        }
                        $product->refresh();
                    }
                }
            }

            $photoIssue = $this->importRowImage($product, $rec);
            if ($photoIssue !== null) {
                $photoNotes[] = "Row {$rowNo}: {$photoIssue}";
            }
        }

        $total = $created + $updated;
        $msg = "Imported {$total} product(s): {$created} new, {$updated} updated, {$skipped} skipped";
        if ($errors !== []) {
            $msg .= '. Problems: ' . implode('; ', array_slice($errors, 0, 3));
        }
        if ($photoNotes !== []) {
            $msg .= '. Photos: ' . implode('; ', array_slice($photoNotes, 0, 2));
        }

        return $total === 0 && $skipped > 0
            ? back()->with('error', $msg)
            : back()->with('success', $msg);
    }

    /** @param array<string, int> $cache */
    private function findOrCreateNamed(string $model, int $biz, string $name, array &$cache): ?int
    {
        if ($name === '') {
            return null;
        }
        $key = strtolower($name);
        if (! array_key_exists($key, $cache)) {
            $cache[$key] = $model::firstOrCreate(['business_id' => $biz, 'name' => $name])->id;
        }

        return $cache[$key];
    }

    /** Read a CSV/TXT file into header-keyed records (first row = headers, case-insensitive). */
    private function csvRecords(string $path): array
    {
        $rows = [];
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return [];
        }
        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $this->recordsFromRows($rows);
    }

    /** Read an xlsx/xls file into header-keyed records; formulas are calculated so the owner's image_url formula resolves to a link. */
    private function sheetRecords(string $path): array
    {
        $sheet = IOFactory::load($path)->getActiveSheet();

        return $this->recordsFromRows($sheet->toArray(null, true, false));
    }

    private function recordsFromRows(array $rows): array
    {
        $header = null;
        $out = [];
        foreach ($rows as $row) {
            $row = array_values((array) $row);
            if ($header === null) {
                $header = array_map(fn ($h) => strtolower(trim((string) $h)), $row);
                if (isset($header[0])) {
                    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
                }
                continue;
            }
            $blank = true;
            foreach ($row as $v) {
                if (trim((string) $v) !== '') {
                    $blank = false;
                    break;
                }
            }
            if ($blank) {
                continue;
            }
            $rec = [];
            foreach ($header as $i => $key) {
                if ($key !== '') {
                    $rec[$key] = $row[$i] ?? null;
                }
            }
            $out[] = $rec;
        }

        return $out;
    }

    /**
     * Resolve one import row's photo, in the owner's order. Returns a plain
     * problem note when a named photo could not be used, null otherwise.
     * The stored value mirrors the manual upload: a relative path on the
     * public disk under products/ (the manual form's ->store('products',
     * 'public')), and gallery entries are stored paths in the same folder.
     */
    private function importRowImage(Product $product, array $rec): ?string
    {
        $url = trim((string) ($rec['image_url'] ?? ''));
        $name = trim((string) ($rec['image_name'] ?? ''));
        $issue = null;

        if ($url !== '') {
            $path = $this->storeRemoteImage($url);
            if ($path !== null) {
                $product->update(['image' => $path]);

                return null;
            }
            $issue = 'photo link could not be downloaded';
        }
        if ($name !== '') {
            $path = $this->copyImportImage(basename($name));
            if ($path !== null) {
                $product->update(['image' => $path]);

                return null;
            }
            $issue ??= 'photo file was not found in the import-images folder';
        }

        $sku = trim((string) $product->sku);
        if ($sku !== '') {
            foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
                $path = $this->copyImportImage($sku . '.' . $ext);
                if ($path === null) {
                    continue;
                }
                $product->update(['image' => $path]);
                $gallery = is_array($product->gallery) ? $product->gallery : [];
                foreach (['_1', '_2'] as $suffix) {
                    $extra = $this->copyImportImage($sku . $suffix . '.' . $ext);
                    if ($extra !== null && ! in_array($extra, $gallery, true)) {
                        $gallery[] = $extra;
                    }
                }
                if ($gallery !== (is_array($product->gallery) ? $product->gallery : [])) {
                    $product->update(['gallery' => $gallery]);
                }

                return null;
            }
        }

        return $issue;
    }

    /**
     * Validate that a remote image URL is safe to fetch server-side (SSRF guard, Q4-001).
     * Allows only http/https to public non-private, non-reserved IP addresses.
     */
    public static function isSafeRemoteImageUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        // Literal IP check first
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        // Resolve DNS A/AAAA records and verify every resolved IP is public
        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (! empty($rec['ipv6'])) {
                        $ips[] = $rec['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }

        return true;
    }

    /** Download a photo link and store it like a manual product upload. Null on any failure. */
    private function storeRemoteImage(string $url): ?string
    {
        if (! self::isSafeRemoteImageUrl($url)) {
            \Illuminate\Support\Facades\Log::warning('Inventory remote image blocked by SSRF guard', [
                'url_host' => parse_url($url, PHP_URL_HOST) ?: 'invalid',
            ]);

            return null;
        }
        try {
            $resp = Http::timeout(10)->withOptions(['allow_redirects' => false])->get($url);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Inventory remote image download failed', [
                'url_host' => parse_url($url, PHP_URL_HOST) ?: 'invalid',
                'error' => $e->getMessage(),
            ]);

            return null;
        }
        if (! $resp->successful()) {
            return null;
        }
        $body = $resp->body();
        if ($body === '' || strlen($body) > 5 * 1024 * 1024) {
            return null;
        }
        $mime = strtolower(trim(explode(';', (string) $resp->header('Content-Type'))[0]));
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime] ?? null;
        if ($ext === null) {
            $urlExt = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (in_array($urlExt, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $ext = $urlExt === 'jpeg' ? 'jpg' : $urlExt;
            }
        }
        if ($ext === null || @getimagesizefromstring($body) === false) {
            return null;
        }
        $path = 'products/' . Str::random(40) . '.' . $ext;
        Storage::disk('public')->put($path, $body);

        return $path;
    }

    /** Copy one file out of public/import-images/ into product storage. Null when absent or not an image file. */
    private function copyImportImage(string $filename): ?string
    {
        $filename = basename($filename);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return null;
        }
        $full = public_path('import-images/' . $filename);
        if (! is_file($full)) {
            return null;
        }
        $contents = @file_get_contents($full);
        if ($contents === false || $contents === '') {
            return null;
        }
        $path = 'products/' . Str::random(40) . '.' . $ext;
        Storage::disk('public')->put($path, $contents);

        return $path;
    }

    /** Export every product of the business in the template column order, as xlsx or csv. */
    public function exportProducts(Request $request)
    {
        $biz = $this->biz($request);
        $format = strtolower((string) $request->query('format', 'xlsx'));
        $cats = ProductCategory::where('business_id', $biz)->pluck('name', 'id');
        $brands = ProductBrand::where('business_id', $biz)->pluck('name', 'id');

        $rows = [self::PRODUCT_SHEET_COLUMNS];
        foreach (Product::where('business_id', $biz)->orderBy('id')->get() as $p) {
            $imageUrl = '';
            $imageName = '';
            if (! empty($p->image)) {
                $imageName = basename((string) parse_url($p->image, PHP_URL_PATH));
                $imageUrl = str_starts_with($p->image, 'http') ? $p->image : url('/storage/' . ltrim($p->image, '/'));
            }
            $rows[] = [
                $p->name, $p->sku, $p->price, $p->cost, $p->stock_qty,
                $p->category_id ? ($cats[$p->category_id] ?? '') : '',
                $p->brand_id ? ($brands[$p->brand_id] ?? '') : '',
                $p->alert_qty, $p->short_description ?? '', $imageUrl, $imageName,
            ];
            // Y3-F10: every variant rides along as its own row (name
            // "Product (Variant)", the variant's own SKU, price and
            // stock) - a variant product used to export as its bare
            // parent row only, so an export-edit-reimport round-trip
            // silently lost every variant's price and stock.
            foreach ($p->variants()->orderBy('id')->get() as $v) {
                $rows[] = [
                    $p->name . ' (' . $v->name . ')', $v->sku ?? '', $v->effectivePrice(), $v->cost ?? $p->cost, $v->stock_qty,
                    $p->category_id ? ($cats[$p->category_id] ?? '') : '',
                    $p->brand_id ? ($brands[$p->brand_id] ?? '') : '',
                    $p->alert_qty, '', '', '',
                ];
            }
        }

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                foreach ($rows as $idx => $r) {
                    if ($idx === 0) {
                        fputcsv($out, $r);
                        continue;
                    }
                    fputcsv($out, array_map(
                        fn ($v) => is_string($v) ? CsvSafe::cell($v) : $v,
                        $r
                    ));
                }
                fclose($out);
            }, 'products.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $ss = new Spreadsheet();
        $ss->getActiveSheet()->fromArray($rows, null, 'A1');

        return $this->xlsxDownload($ss, 'products.xlsx');
    }

    /** Blank import template: headers plus two example rows; J2 carries the owner's image_url formula. */
    public function templateProducts(Request $request)
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->fromArray([self::PRODUCT_SHEET_COLUMNS], null, 'A1');
        $sheet->fromArray(['Cotton Panjabi', 'SP-001', 1250, 800, 50, 'Panjabi', '', 5, 'Soft cotton panjabi', null, ''], null, 'A2');
        // The photo link builds itself from the SKU cell — no URL is typed by hand.
        $sheet->setCellValue('J2', '="https://scalenowbd.com/import-images/"&B2&".jpg"');
        $sheet->fromArray(['Silk Saree', 'SP-002', 3400, 2200, 30, 'Saree', '', 5, '', '', 'SP-002.jpg'], null, 'A3');
        foreach (range('A', 'K') as $col) {
            $sheet->getColumnDimension($col)->setWidth(in_array($col, ['A', 'I', 'J'], true) ? 30 : 14);
        }

        return $this->xlsxDownload($ss, 'product-import-template.xlsx');
    }

    private function xlsxDownload(Spreadsheet $ss, string $filename)
    {
        return response()->streamDownload(function () use ($ss) {
            (new XlsxWriter($ss))->save('php://output');
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function updateProduct(Request $request, Product $product)
    {
        abort_unless($product->business_id === $this->biz($request), 403);
        // Z4-L1 on the update path: the recipe is only replaced when
        // the form says it carries one (components_present), so the
        // at-least-one-component rule applies under that same
        // condition, judged on the type this save leaves behind.
        $this->validateComponents($request, (int) $product->business_id,
            $request->boolean('components_present') && ($request->input('type') ?? $product->type) === 'combo');
        $oldImage = $product->image;
        $data = $this->productData($request, $product);
        unset($data['stock_qty']); // stock changes go through Adjust, never the edit form
        $product->update($data);
        // A replaced or removed photo leaves no orphan behind (F5).
        if (array_key_exists('image', $data) && $data['image'] !== $oldImage) {
            $this->deleteStoredProductImage($oldImage, $product->id);
        }

        // Combo recipe (K-M3): the product form's components picker sends
        // components[] together with components_present=1 - only then is
        // the recipe replaced, so an edit that never touches the picker
        // (or an older form) leaves the existing recipe alone. Same
        // acceptance shape as storeProduct().
        if ($product->type === 'combo' && $request->boolean('components_present')) {
            ComboComponent::where('combo_product_id', $product->id)->delete();
            foreach ((array) $request->input('components', []) as $c) {
                if (! empty($c['product_id']) && (int) $c['product_id'] !== $product->id) {
                    ComboComponent::create(['business_id' => $product->business_id, 'combo_product_id' => $product->id,
                        'component_product_id' => (int) $c['product_id'], 'qty' => max(1, (int) ($c['qty'] ?? 1))]);
                }
            }
        }

        // Best-effort queued sync of updated photo/price/details to WooCommerce.
        \App\Jobs\Integrations\PushWooProductJob::dispatchForProduct((int) $product->business_id, (int) $product->id, true);

        return back()->with('success', __('Product updated'));
    }

    public function destroyProduct(Request $request, Product $product)
    {
        abort_unless($product->business_id === $this->biz($request), 403);
        // Guard (Hunt G-1 + Note 15): a product with real operational
        // history (orders, purchases, reserved stock, non-opening stock
        // movements, stocked variants, or combo references) must never
        // be hard-deleted. A brand-new product that ONLY has its own
        // creation opening stock row and zero operational activity CAN
        // be cleanly deleted along with that opening row.
        $hasOperationalLedger = StockLedger::where('product_id', $product->id)
            ->where(function ($q) {
                $q->where('type', '!=', 'adjust_in')
                    ->orWhere('reason', '!=', 'Initial Stock');
            })
            ->exists();
        $hasPurchases = \Illuminate\Support\Facades\Schema::hasTable('purchase_items')
            && DB::table('purchase_items')->where('product_id', $product->id)->exists();
        $hasHistory = (int) $product->reserved_qty > 0
            || \App\Models\OrderItem::where('product_id', $product->id)->exists()
            || $hasPurchases
            || $hasOperationalLedger
            // CRUD gate 2026-12-20: variant stock created on the product
            // form carries no ledger row of its own, so a stocked
            // variant product passed this guard and its units vanished;
            // and a product a combo recipe uses must not be pulled out
            // from under the combo (it then read out of stock forever).
            || ProductVariant::where('product_id', $product->id)
                ->where(fn ($q) => $q->where('stock_qty', '>', 0)->orWhere('reserved_qty', '>', 0))->exists()
            || ComboComponent::where('component_product_id', $product->id)->exists();
        if ($hasHistory) {
            return back()->with('error', __('This product cannot be deleted - it has orders, stock history, reserved stock, variant stock, or a combo uses it. Deactivate it instead.'));
        }
        $image = $product->image;
        // Clean up the opening stock ledger row (if any) and related
        // unreferenced child rows atomically with the product delete.
        DB::transaction(function () use ($product) {
            StockLedger::where('product_id', $product->id)->delete();
            ProductVariant::where('product_id', $product->id)->delete();
            ComboComponent::where('combo_product_id', $product->id)->delete();
            BranchStock::where('product_id', $product->id)->delete();
            $product->delete();
        });
        // The photo file goes with the product (Hunt Y4 F5).
        $this->deleteStoredProductImage($image);

        return back()->with('success', __('Product deleted'));
    }

    public function copyProduct(Request $request, Product $product)
    {
        abort_unless($product->business_id === $this->biz($request), 403);
        $copy = $product->replicate();
        $copy->name = $product->name . ' (Copy)';
        // Unique SKU per copy (Hunt W W9): always appending the same
        // "-COPY" made a second copy of the same product crash on the
        // (business_id, sku) unique constraint. Increment the suffix
        // until it is free.
        $baseSku = $product->sku . '-COPY';
        $sku = $baseSku;
        $n = 2;
        while (Product::where('business_id', $product->business_id)->where('sku', $sku)->exists()) {
            $sku = $baseSku . '-' . $n;
            $n++;
        }
        $copy->sku = $sku;
        $copy->barcode = null; // one barcode points at one product only
        $copy->stock_qty = 0;
        $copy->reserved_qty = 0;
        $copy->save();

        // The copy must sell like the original: carry the variant rows
        // (with their stock - it is a fresh listing of the same goods)
        // and the combo recipe. Before this, both were silently lost
        // and the copy could never be sold (Hunt W W9).
        foreach (ProductVariant::where('product_id', $product->id)->get() as $v) {
            $vc = $v->replicate();
            $vc->product_id = $copy->id;
            $vc->reserved_qty = 0;
            // Variant SKUs stay unique per shop too (CRUD gate): the
            // import matches a sheet row to a variant BY SKU, so a
            // copied duplicate made it update whichever came first.
            if (! empty($vc->sku)) {
                $base = $vc->sku . '-COPY';
                $vsku = $base;
                $n = 2;
                while (ProductVariant::where('business_id', $product->business_id)->where('sku', $vsku)->exists()) {
                    $vsku = $base . '-' . $n;
                    $n++;
                }
                $vc->sku = $vsku;
            }
            $vc->save();
        }
        foreach (ComboComponent::where('combo_product_id', $product->id)->get() as $c) {
            ComboComponent::create([
                'business_id' => $product->business_id,
                'combo_product_id' => $copy->id,
                'component_product_id' => $c->component_product_id,
                'qty' => $c->qty,
            ]);
        }

        return back()->with('success', __('Product copied'));
    }

    public function toggleProduct(Request $request, Product $product)
    {
        abort_unless($product->business_id === $this->biz($request), 403);
        $field = $request->input('field');
        abort_unless(in_array($field, ['is_active', 'manage_stock', 'featured'], true), 422);
        $product->update([$field => ! $product->{$field}]);

        return back();
    }

    public function adjustStock(Request $request, Product $product)
    {
        abort_unless($product->business_id === $this->biz($request), 403);
        $data = $request->validate([
            'delta' => ['required', 'integer', 'not_in:0'],
            'reason' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        if ($derived = $this->stock->derivedPoolError($product)) {
            return back()->with('error', $derived);
        }
        try {
            $this->stock->adjust($product, $data['delta'], $data['reason'] ?? 'Manual Adjustment', $data['note'] ?? null, $request->user());
        } catch (\RuntimeException $e) {
            // StockService floor refusal (below zero / into reserved).
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Stock adjusted'));
    }

    // ---------------- Taxonomy / variants / groups ----------------

    public function storeCategory(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'parent_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')->where('business_id', $this->biz($request))]]);
        // One category per name per shop (CRUD gate): the product form's
        // inline add pressed again - any case, stray spaces - made twins
        // the seller then had to guess between.
        $data['name'] = trim($data['name']);
        $cat = ProductCategory::where('business_id', $this->biz($request))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])->first();
        if (! $cat) {
            $cat = ProductCategory::create(['business_id' => $this->biz($request)] + $data);
        }

        if ($request->wantsJson()) {
            return response()->json(['category' => ['id' => $cat->id, 'name' => $cat->name]], 201);
        }

        return back()->with('success', __('Category created'));
    }

    public function destroyCategory(Request $request, ProductCategory $category)
    {
        abort_unless($category->business_id === $this->biz($request), 403);
        Product::where('category_id', $category->id)->update(['category_id' => null]);
        ProductCategory::where('parent_id', $category->id)->update(['parent_id' => null]);
        $category->delete();

        return back()->with('success', __('Category deleted'));
    }

    public function storeBrand(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $data['name'] = trim($data['name']);
        $brand = ProductBrand::where('business_id', $this->biz($request))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])->first();
        if (! $brand) {
            $brand = ProductBrand::create(['business_id' => $this->biz($request)] + $data);
        }

        if ($request->wantsJson()) {
            return response()->json(['brand' => ['id' => $brand->id, 'name' => $brand->name]], 201);
        }

        return back()->with('success', __('Brand created'));
    }

    public function destroyBrand(Request $request, ProductBrand $brand)
    {
        abort_unless($brand->business_id === $this->biz($request), 403);
        Product::where('brand_id', $brand->id)->update(['brand_id' => null]);
        $brand->delete();

        return back()->with('success', __('Brand deleted'));
    }

    /** One variant SKU per shop: the import matches sheet rows to variants by SKU. */
    private function refuseDuplicateVariantSku(?string $sku, int $biz, ?int $ignoreId = null): void
    {
        $sku = trim((string) $sku);
        if ($sku === '') {
            return;
        }
        $dupe = ProductVariant::where('business_id', $biz)->where('sku', $sku)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()
            || Product::where('business_id', $biz)->where('sku', $sku)->exists();
        if ($dupe) {
            throw ValidationException::withMessages([
                'sku' => [__('Another product or variant in your shop already uses this Product Code (SKU).')],
            ]);
        }
    }

    public function storeVariant(Request $request, Product $product)
    {
        abort_unless($product->business_id === $this->biz($request), 403);
        // The reverse door of the variant-component rule (CRUD gate):
        // the combo save refuses a variant product, but adding a
        // variant afterwards - to a product a combo already uses, or
        // to the combo itself - broke the combo the same way, reading
        // out of stock forever with no explanation.
        if ($product->type === 'combo' || ComboComponent::where('component_product_id', $product->id)->exists()) {
            return back()->with('error', __('Variants cannot be added here - this product is a combo or a combo uses it as a component. Remove it from the combo first.'));
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:120'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'stock_qty' => ['nullable', 'integer', 'min:0'],
        ]);
        $this->refuseDuplicateVariantSku($data['sku'] ?? null, (int) $product->business_id);
        // A cleared stock box arrives as null, but the column is NOT NULL
        // (same family as the product cost fix) — an omitted stock is 0.
        $data['stock_qty'] = $data['stock_qty'] ?? 0;
        ProductVariant::create(['business_id' => $product->business_id, 'product_id' => $product->id] + $data);

        return back()->with('success', __('Variant added'));
    }

    /**
     * Edit an existing variant (Hunt Z4-M1): name/sku/price/cost are
     * plain field saves, but stock is NEVER written directly - a
     * stock_delta rides along to StockService::adjustVariant, which
     * books it in the ledger under the same floor rules as a product
     * adjustment. Before this, a mistyped variant price or stock
     * could not be corrected at all (delete is guarded once the
     * variant has orders).
     */
    public function updateVariant(Request $request, ProductVariant $variant)
    {
        abort_unless($variant->business_id === $this->biz($request), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:120'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'stock_delta' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:120'],
        ]);
        // Only a CHANGED code is judged: the row form resends the
        // existing SKU and offers no box to fix a legacy duplicate,
        // so refusing it would block every price/stock correction.
        if (trim((string) ($data['sku'] ?? '')) !== trim((string) $variant->sku)) {
            $this->refuseDuplicateVariantSku($data['sku'] ?? null, (int) $variant->business_id, $variant->id);
        }
        $delta = (int) ($data['stock_delta'] ?? 0);
        if ($delta !== 0) {
            try {
                $this->stock->adjustVariant($variant, $delta, $data['reason'] ?? 'Manual Adjustment', null, $request->user());
            } catch (\RuntimeException $e) {
                // StockService floor refusal (below zero / into reserved).
                return back()->with('error', $e->getMessage());
            }
        }
        $variant->update([
            'name' => $data['name'],
            'sku' => $data['sku'] ?? null,
            'price' => $data['price'] ?? null,
            'cost' => $data['cost'] ?? null,
        ]);

        return back()->with('success', __('Variant updated'));
    }

    public function destroyVariant(Request $request, ProductVariant $variant)
    {
        abort_unless($variant->business_id === $this->biz($request), 403);
        // Guard (Hunt W W8), same family as the product delete guard:
        // deleting a variant that holds stock makes those units vanish
        // with no ledger row, and order items keep a variant_id that
        // points at nothing (the column has no foreign key). Refuse
        // while the variant holds stock or appears on any order item.
        $hasHistory = (int) $variant->stock_qty > 0
            || (int) $variant->reserved_qty > 0
            || \App\Models\OrderItem::where('variant_id', $variant->id)->exists();
        if ($hasHistory) {
            return back()->with('error', __('This variant cannot be deleted - it has stock or appears on orders.'));
        }
        $variant->delete();

        return back()->with('success', __('Variant deleted'));
    }

}
