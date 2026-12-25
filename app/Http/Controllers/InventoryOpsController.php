<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Purchase;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WarrantyClaim;
use App\Services\StockService;
use App\Support\DhakaTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class InventoryOpsController extends Controller
{
    public function __construct(private StockService $stock, private readonly \App\Services\SettingsService $settings) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    // ---------------- Stock Ledger + Integrity ----------------

    public function ledger(Request $request)
    {
        $biz = $this->biz($request);
        $q = StockLedger::where('business_id', $biz)->with(['product:id,name,sku,image', 'user:id,name']);
        if ($s = $request->query('search')) {
            // The box says "SKU / Variant / Product": a variant's own
            // name/SKU must find its movements too.
            $q->where(fn ($w) => $w
                ->whereHas('product', fn ($x) => $x->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"))
                ->orWhereIn('variant_id', \App\Models\ProductVariant::where('business_id', $biz)
                    ->where(fn ($x) => $x->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"))->select('id')));
        }
        if ($t = $request->query('type')) {
            $q->where('type', $t);
        }
        if ($supplierId = $request->query('supplier')) {
            // Purchase stock-ins carry reference PUR-{id}; the supplier
            // lives on that purchase. Filter to those ledger rows only.
            $refs = Purchase::where('business_id', $biz)->where('supplier_id', (int) $supplierId)
                ->pluck('id')->map(fn ($id) => 'PUR-' . $id)->all();
            $q->whereIn('reference', $refs ?: ['PUR-0']);
        }
        if ($d = $request->query('direction')) {
            $q->whereIn('type', $d === 'in'
                ? ['return_in', 'adjust_in', 'transfer_in']
                : ['ship_out', 'adjust_out', 'transfer_out', 'damage']);
        }
        if ($from = $request->query('from')) {
            $q->where('created_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $q->where('created_at', '<=', $to . ' 23:59:59');
        }
        $rows = $q->orderByDesc('id')->paginate(25)->withQueryString();

        $all = StockLedger::where('business_id', $biz);
        // Cards describe the ACTIVE catalogue's physical units - the
        // same set and figure as the Products header (variant pools
        // included, combos adding nothing of their own), so Closing
        // and Total Stock are one number. The integrity REPLAY below
        // stays product-pool only: variant movements never rode on
        // products.stock_qty and folding them in would fake a mismatch.
        // Transfers are in neither card: units moving between own
        // branches are not stock in or out of the shop.
        $activeProducts = Product::where('business_id', $biz)->where('is_active', true)->get();
        $poolRows = (clone $all)->whereIn('product_id', $activeProducts->pluck('id'));
        $inQty = (clone $poolRows)->whereIn('type', ['return_in', 'adjust_in'])->sum('qty');
        $outQty = (clone $poolRows)->whereIn('type', ['ship_out', 'adjust_out', 'damage'])->sum('qty');
        // The "Stock Out" card means units that left through SALES (ship_out)
        // — adjustments and damage have their own cards, and folding them in
        // here counted a ±20 adjustment as sales out.
        $salesOutQty = (clone $poolRows)->where('type', 'ship_out')->sum('qty');
        $adjNet = (clone $poolRows)->where('type', 'adjust_in')->sum('qty') - (clone $poolRows)->where('type', 'adjust_out')->sum('qty');
        $damageQty = (clone $poolRows)->where('type', 'damage')->sum('qty');
        $closing = (int) $activeProducts->sum(fn ($prod) => $this->stock->physicalQty($prod));

        // Integrity: replay each product's ledger (signed) and compare with its stored stock_qty.
        $signed = ['reserve' => 0, 'release_reserve' => 0, 'ship_out' => -1, 'return_in' => 1,
            'adjust_in' => 1, 'adjust_out' => -1, 'transfer_in' => 0, 'transfer_out' => 0, 'damage' => -1];
        $balances = StockLedger::where('business_id', $biz)->whereNull('variant_id')->get(['product_id', 'type', 'qty'])
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->sum(fn ($r) => ($signed[$r->type] ?? 0) * $r->qty));
        $products = Product::where('business_id', $biz)->get();
        $openings = (array) $this->settings->bizGet($biz, "inventory.{$biz}.opening_balances", 'inventory.opening_balances', []);
        $findings = [];
        $accurate = 0;
        foreach ($products as $p) {
            // Opening balance = stock that existed before the first ledger row; seeded
            // by the inventory seeder, or derived as current minus net movement.
            $net = (int) ($balances[$p->id] ?? 0);
            $opening = array_key_exists($p->id, $openings) ? (int) $openings[$p->id] : ($p->stock_qty - $net);
            $expected = $opening + $net;
            if ($expected === $p->stock_qty) {
                $accurate++;
            } else {
                $findings[] = ['kind' => 'Ledger Mismatch', 'product' => $p->name, 'sku' => $p->sku,
                    'text' => "ledger says {$expected}, stock shows {$p->stock_qty}"];
            }
            if ($p->type === 'combo' && $p->components()->exists()) {
                // A combo with a recipe carries no stock of its own -
                // every movement belongs on its components (K-H1). Any
                // units sitting on the combo's own row are drift: they
                // promise stock no component backs.
                if ((int) $p->stock_qty !== 0 || (int) $p->reserved_qty !== 0) {
                    $findings[] = ['kind' => 'Combo Parent Drift', 'product' => $p->name, 'sku' => $p->sku,
                        'text' => "combo carries its own stock ({$p->stock_qty}) / reservations ({$p->reserved_qty}) - movements belong on its components"];
                }
            }
        }
        $accuracy = $products->count() ? round($accurate / $products->count() * 100, 1) : 100;

        $purIds = collect($rows->items())->map(fn ($r) => preg_match('/^PUR-(\d+)$/', (string) $r->reference, $m) ? (int) $m[1] : null)->filter()->unique()->all();
        $supplierByPurchase = Purchase::where('business_id', $biz)->whereIn('id', $purIds ?: [0])
            ->with('supplier:id,name,phone')->get()
            ->mapWithKeys(fn ($pur) => [$pur->id => $pur->supplier ? ['id' => $pur->supplier->id, 'name' => $pur->supplier->name, 'phone' => $pur->supplier->phone] : null])->all();

        return Inertia::render('Inventory/Ledger', [
            'rows' => $rows->through(fn ($r) => [
                'id' => $r->id,
                'created_at' => DhakaTime::fmt($r->created_at, 'd M Y, h:i A'),
                'product' => $r->product ? ['name' => $r->product->name, 'sku' => $r->product->sku, 'image' => $r->product->image] : null,
                'type' => $r->type,
                // A reserve is a hold, not an in/out — labelling it '—' made
                // reserve rows read as empty. Name what actually happened.
                'direction' => in_array($r->type, ['return_in', 'adjust_in', 'transfer_in'], true) ? 'In' : ($r->type === 'reserve' ? 'Hold' : ($r->type === 'release_reserve' ? 'Released' : 'Out')),
                'qty' => $r->qty,
                'prev_stock' => $r->prev_stock,
                'new_stock' => $r->new_stock,
                'unit_cost' => $r->unit_cost,
                'value_impact' => $r->value_impact,
                'reference' => $r->reference,
                'purchase_id' => preg_match('/^PUR-(\d+)$/', (string) $r->reference, $m) ? (int) $m[1] : null,
                'supplier' => (preg_match('/^PUR-(\d+)$/', (string) $r->reference, $m) ? ($supplierByPurchase[(int) $m[1]] ?? null) : null),
                'branch' => $r->branch_id ? Branch::find($r->branch_id)?->name : null,
                'updated_by' => $r->user?->name,
                'reason' => $r->reason,
                'note' => $r->note,
                'status' => $r->status,
            ]),
            'cards' => [
                'opening' => $closing - ((int) $inQty - (int) $outQty),
                'stock_in' => (int) $inQty,
                'stock_out' => (int) $salesOutQty,
                'closing' => $closing,
                'adjustment' => (int) $adjNet,
                'damage' => (int) $damageQty,
            ],
            'rail' => [
                'total_movements' => (clone $all)->count(),
                // Opening stock on product creation / import is written as an
                // adjustment row but is NOT a manual adjustment — exclude it.
                'manual_today' => (clone $all)->whereIn('type', ['adjust_in', 'adjust_out'])
                    ->whereNotIn('reason', ['Initial Stock', 'Import'])
                    ->whereBetween('created_at', DhakaTime::dayBoundsUtc(DhakaTime::today()))->count(),
                'accuracy' => $accuracy,
            ],
            'findings' => $findings,
            'products' => Product::where('business_id', $biz)->orderBy('name')->get(['id', 'name', 'sku', 'stock_qty']),
            'insights' => [
                // Through Product::available() — a combo's own row is
                // always 0; what matters is how many combos it can make.
                // Variant-aware and active-only, like the Dashboard:
                // Product::available() read a stocked variant product's
                // 0 parent row as a stockout.
                'low_stock' => $activeProducts->filter(fn ($p) => $this->stock->sellableAvailable($p) > 0 && $this->stock->sellableAvailable($p) <= $p->alert_qty)->count(),
                'stockout_risk' => $activeProducts->filter(fn ($p) => $this->stock->sellableAvailable($p) <= 0)->count(),
                'fast_moving' => StockLedger::where('business_id', $biz)->where('type', 'ship_out')->select('product_id', DB::raw('SUM(qty) as total'))->groupBy('product_id')->having('total', '>=', 10)->count(),
                'high_adjustments' => StockLedger::where('business_id', $biz)->whereIn('type', ['adjust_in', 'adjust_out'])->select('product_id', DB::raw('COUNT(*) as c'))->groupBy('product_id')->having('c', '>=', 3)->count(),
            ],
            'filters' => $request->only(['search', 'type', 'direction', 'from', 'to', 'supplier']),
            'suppliers' => Supplier::where('business_id', $biz)->orderBy('name')->get(['id', 'name'])->all(),
        ]);
    }

    public function reconcile(Request $request)
    {
        // The form sends only typed boxes, but a typed-then-cleared box
        // arrives as '' (null here) and saving with nothing typed as an
        // empty array - both used to 422 invisibly and lose every other
        // count on the page. Blanks mean "not counted".
        $request->merge(['counts' => array_filter(
            (array) $request->input('counts', []),
            fn ($v) => $v !== null && $v !== ''
        )]);
        if ($request->input('counts') === []) {
            return back()->with('error', __('Type at least one physical count first.'));
        }
        $data = $request->validate([
            'counts' => ['required', 'array'],
            'counts.*' => ['integer', 'min:0'],
        ]);
        $biz = $this->biz($request);
        $changed = 0;
        $refused = null;
        foreach ($data['counts'] as $pid => $counted) {
            $p = Product::where('business_id', $biz)->find($pid);
            if (! $p) {
                continue;
            }
            if ($derived = $this->stock->derivedPoolError($p)) {
                $refused = $derived;
                continue;
            }
            try {
                if ($this->stock->reconcile($p, (int) $counted, $request->user())) {
                    $changed++;
                }
            } catch (\RuntimeException $e) {
                // A count below the reserved quantity is refused by the
                // stock floor; keep the other rows and say why this one
                // was not saved.
                $refused = $e->getMessage();
            }
        }
        if ($refused !== null) {
            return back()->with('error', $refused);
        }

        return back()->with('success', $changed ? __('Reconciliation saved - :count product(s) adjusted', ['count' => $changed]) : __('Everything already matches'));
    }

    // ---------------- Branches + Transfers ----------------

    public function branches(Request $request)
    {
        $biz = $this->biz($request);
        $branchStockEnabled = (bool) $this->settings->bizGet($biz, "inventory.{$biz}.branch_stock_enabled", 'inventory.branch_stock_enabled', false);
        // Hunt G-3: while branch stock is OFF, nothing keeps branch_stock
        // in sync (receives, imports, shipments and deletes never touch
        // it), so the page must not present it as live fact. Derive the
        // figures from the products table instead: the whole real stock
        // pool sits in the default branch (the first active branch, the
        // same convention storeProduct uses for opening stock), and every
        // other branch honestly shows zero.
        $realProducts = $branchStockEnabled ? collect() : Product::where('business_id', $biz)->orderBy('name')->get();
        $defaultBranchId = Branch::where('business_id', $biz)->where('is_active', true)->orderBy('id')->value('id')
            ?? Branch::where('business_id', $biz)->orderBy('id')->value('id');
        $branches = Branch::where('business_id', $biz)->orderBy('id')->get()->map(function ($b) use ($branchStockEnabled, $realProducts, $defaultBranchId) {
            if ($branchStockEnabled) {
                $stock = BranchStock::where('branch_id', $b->id)->get();
                $rows = $stock->map(fn ($s) => ['product_id' => $s->product_id, 'qty' => $s->qty])->values();
                $count = $stock->count();
                $total = (int) $stock->sum('qty');
            } elseif ($b->id === $defaultBranchId) {
                $rows = $realProducts->map(fn ($prod) => ['product_id' => $prod->id, 'qty' => (int) $prod->stock_qty])->values();
                $count = $realProducts->count();
                $total = (int) $realProducts->sum('stock_qty');
            } else {
                $rows = collect();
                $count = 0;
                $total = 0;
            }
            return [
                'id' => $b->id, 'name' => $b->name, 'type' => $b->type, 'address' => $b->address,
                'phone' => $b->phone, 'is_active' => (bool) $b->is_active,
                'products_count' => $count,
                'total_qty' => $total,
                'stock' => $rows,
            ];
        });
        $transfers = StockTransfer::where('business_id', $biz)->orderByDesc('id')->get()->map(fn ($t) => [
            'id' => $t->id, 'from_branch_id' => $t->from_branch_id, 'to_branch_id' => $t->to_branch_id,
            'product_id' => $t->product_id, 'qty' => $t->qty, 'cartons' => $t->cartons, 'status' => $t->status, 'note' => $t->note,
            'created_at' => DhakaTime::fmt($t->created_at, 'd M Y'),
        ]);

        return Inertia::render('Inventory/Branches', [
            'branches' => $branches,
            'stats' => [
                'branches' => $branches->count(),
                'stores' => $branches->where('type', 'store')->count(),
                'warehouses' => $branches->where('type', 'warehouse')->count(),
                'central' => $branches->where('type', 'central')->count(),
            ],
            'branchStockEnabled' => $branchStockEnabled,
            'cartonsEnabled' => (bool) $this->settings->bizGet($biz, "inventory.{$biz}.warehouse_cartons", 'inventory.warehouse_cartons', false),
            'transfers' => $transfers,
            'products' => Product::where('business_id', $biz)->orderBy('name')->get(['id', 'name', 'sku', 'stock_qty']),
        ]);
    }

    public function toggleBranchStock(Request $request)
    {
        $biz = $this->biz($request);
        $enabled = ! (bool) $this->settings->bizGet($biz, "inventory.{$biz}.branch_stock_enabled", 'inventory.branch_stock_enabled', false);
        $this->settings->set("inventory.{$biz}.branch_stock_enabled", $enabled, $request->user()?->id);
        if ($enabled) {
            // Hunt K-H4: turning the feature ON must start from the truth.
            // The stored branch_stock rows were never kept in sync while
            // the feature was off (and the seeded rows never matched), so
            // re-derive them from products before the page believes them.
            $this->stock->rederiveBranchStock($biz);
        }

        return back()->with('success', $enabled ? __('Branch stock turned on') : __('Branch stock turned off'));
    }

    public function storeBranch(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string', 'in:store,warehouse,central'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
        ]);
        $biz = $this->biz($request);
        Branch::create(['business_id' => $biz] + $data);
        // Y1-F7: if branch stock was switched ON while the shop had
        // no branch, the toggle-ON derivation had nothing to land on
        // and the product pools were never seeded. Creating a branch
        // into that void seeds them now - the whole pool lands on
        // this (first/default) branch, the same rule as toggle-ON.
        if ($this->stock->branchStockEnabled($biz)
            && ! BranchStock::where('business_id', $biz)->exists()) {
            $this->stock->rederiveBranchStock($biz);
        }

        return back()->with('success', __('Branch added'));
    }

    public function updateBranch(Request $request, Branch $branch)
    {
        abort_unless($branch->business_id === $this->biz($request), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string', 'in:store,warehouse,central'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
        ]);
        $branch->update($data);

        return back()->with('success', __('Branch updated'));
    }

    public function destroyBranch(Request $request, Branch $branch)
    {
        abort_unless($branch->business_id === $this->biz($request), 403);
        // Y3-F7: deleting a branch that still holds stock used to wipe
        // its branch_stock rows with it, silently breaking the
        // SUM(branch_stock) == products.stock_qty invariant - the units
        // still existed in the pool but no screen could say where they
        // were. Refuse, mirroring the product/variant delete guards;
        // the seller transfers the stock out first.
        // Round 10 (live pass): the guard only means anything while
        // branch stock is ENABLED. With the feature OFF the rows are
        // inert leftovers - nothing reads them (the Branches page
        // derives its figures from products) and turning the feature
        // back ON re-derives every pool from products anyway - so an
        // OFF-era branch must be deletable, rows and all, instead of
        // being trapped behind a guard it can never satisfy (there may
        // be no other branch to transfer to).
        // A sent transfer still points at this branch: deleting it
        // dangles the transfer, and cancelling later would recreate
        // branch_stock for a branch that no longer exists.
        if (StockTransfer::where('business_id', $branch->business_id)->where('status', 'sent')
            ->where(fn ($w) => $w->where('from_branch_id', $branch->id)->orWhere('to_branch_id', $branch->id))->exists()) {
            return back()->with('error', __('This branch has a transfer still in transit - receive or cancel it before deleting the branch.'));
        }
        if ($this->stock->branchStockEnabled((int) $branch->business_id)
            && BranchStock::where('branch_id', $branch->id)->where('qty', '>', 0)->exists()) {
            return back()->with('error', __('This branch still holds stock - move its stock to another branch before deleting it.'));
        }
        BranchStock::where('branch_id', $branch->id)->delete();
        $branch->delete();

        return back()->with('success', __('Branch deleted'));
    }

    public function storeTransfer(Request $request)
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            // Y3-F5: both branches must exist AND belong to this
            // business (the scoped-exists rule Hunt W applied to the
            // other inventory forms). A phantom or foreign branch id
            // used to be accepted and firstOrCreate()d a branch_stock
            // row for it, stranding the units where no screen can
            // reach them.
            'from_branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('business_id', $biz)],
            'to_branch_id' => ['required', 'integer', 'different:from_branch_id', Rule::exists('branches', 'id')->where('business_id', $biz)],
            'product_id' => ['required', 'integer'],
            'qty' => ['required', 'integer', 'min:1'],
            'cartons' => ['nullable', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        // Hunt K-H5: a transfer may not exceed what the source branch
        // actually holds for this product - the old check-less path let
        // one typo drive a branch to -997. "Available" mirrors exactly
        // what the Branches page shows: the branch_stock row while the
        // feature is ON; while OFF, the whole pool on the default branch
        // and zero anywhere else (the page's own derivation).
        $product = Product::where('business_id', $biz)->find($data['product_id']);
        // Z3-OBS3: a product that is not this shop's (foreign or
        // nonexistent) is a 404, not the 302 "not enough stock"
        // back-redirect a missing product used to fall into.
        abort_unless($product, 404);
        // While branch stock is OFF nothing reads branch_stock (the
        // page derives the whole pool onto the default branch) and
        // switching it ON re-derives every pool - so an OFF-era
        // transfer moved nothing the seller could see and was silently
        // wiped later, leaving a sent row and negative branch rows.
        // The page's own copy says transfers work when it is on.
        if (! $this->stock->branchStockEnabled($biz)) {
            return back()->with('error', __('Turn on Branch Stock first - transfers move stock between branches only while it is on.'));
        }
        if ($derived = $this->stock->derivedPoolError($product)) {
            return back()->with('error', $derived);
        }
        $available = 0;
        if ($product) {
            if ($this->stock->branchStockEnabled($biz)) {
                $available = (int) (BranchStock::where('branch_id', $data['from_branch_id'])
                    ->where('product_id', $product->id)->value('qty') ?? 0);
            } elseif ((int) $data['from_branch_id'] === (int) $this->stock->defaultBranchId($biz)) {
                $available = (int) $product->stock_qty;
            }
        }
        // R6: reservations are fulfilled from the default branch (every
        // ship/return sync lands there), so what the default branch
        // holds against pending orders is not transferable - moving it
        // out left the branch to be driven negative the moment the
        // order shipped. Other branches owe no reservations and keep
        // their full physical quantity.
        if ($product && (int) $data['from_branch_id'] === (int) $this->stock->defaultBranchId($biz)) {
            $available = max(0, $available - (int) $product->reserved_qty);
        }
        if ((int) $data['qty'] > $available) {
            return back()->with('error', __('Not enough stock in the source branch - only :available available.', ['available' => $available]));
        }
        $transfer = StockTransfer::create(['business_id' => $biz, 'user_id' => $request->user()->id, 'status' => 'sent'] + $data);
        $this->stock->applyTransfer($transfer, $request->user());

        return back()->with('success', __('Transfer sent'));
    }

    public function updateTransfer(Request $request, StockTransfer $transfer)
    {
        abort_unless($transfer->business_id === $this->biz($request), 403);
        $data = $request->validate(['status' => ['required', 'string', 'in:received,cancelled']]);
        // R7: a cancelled transfer is terminal. Its movement was already
        // reversed, so flipping it to 'received' would claim goods
        // arrived that were taken back out, and a second cancel would
        // reverse the same units twice.
        if ($transfer->status === 'cancelled') {
            return back()->with('error', __('This transfer is already cancelled.'));
        }
        // Received is terminal too: cancelling after receipt used to
        // only relabel the row - the reversal below runs for 'sent'
        // alone, so the units stayed at the receiver under a
        // "Cancelled" badge.
        if ($transfer->status === 'received' && $data['status'] === 'cancelled') {
            return back()->with('error', __('This transfer was already received - send the stock back with a new transfer instead.'));
        }
        if ($data['status'] === 'cancelled' && $transfer->status === 'sent') {
            // R7: reversing takes the units back out of the receiving
            // branch - refuse when it no longer holds them (they may
            // have been transferred on or sold), instead of driving
            // that branch negative.
            if ($this->stock->branchStockEnabled($transfer->business_id)) {
                $heldAtReceiver = (int) (BranchStock::where('branch_id', $transfer->to_branch_id)
                    ->where('product_id', $transfer->product_id)->value('qty') ?? 0);
                if ($heldAtReceiver < (int) $transfer->qty) {
                    return back()->with('error', __('Cannot cancel this transfer - the receiving branch no longer holds the units.'));
                }
            }
            // reverse the branch movement
            $reverse = $transfer->replicate();
            $reverse->from_branch_id = $transfer->to_branch_id;
            $reverse->to_branch_id = $transfer->from_branch_id;
            $this->stock->applyTransfer($reverse, $request->user());
        }
        $transfer->update(['status' => $data['status']]);

        return back()->with('success', __('Transfer updated'));
    }

    // ---------------- Warranty ----------------

    public function warranty(Request $request)
    {
        $biz = $this->biz($request);
        $q = WarrantyClaim::where('business_id', $biz);
        if ($s = $request->query('search')) {
            $q->where(fn ($w) => $w->where('claim_no', 'like', "%{$s}%")->orWhere('customer_name', 'like', "%{$s}%")
                ->orWhere('customer_phone', 'like', "%{$s}%")->orWhere('serial_no', 'like', "%{$s}%")
                ->orWhere('invoice_no', 'like', "%{$s}%"));
        }
        if ($st = $request->query('status')) {
            if ($st === 'overdue') {
                $q->whereNotIn('status', ['closed', 'rejected', 'cancelled'])->whereNotNull('due_date')->where('due_date', '<', DhakaTime::today());
            } elseif ($st !== 'everything') {
                $q->where('status', $st);
            }
        }
        $claims = $q->orderByDesc('id')->paginate(20)->withQueryString();

        $defaults = [
            'types' => ['Brand Warranty', 'Service Warranty'],
            'resolutions' => ['Repaired', 'Replaced', 'Refunded', 'No Fault Found'],
            'reject_reasons' => ['Physical Damage', 'Water Damage', 'Warranty Expired', 'Unauthorized Repair', 'No Defect Found'],
            'cancel_reasons' => ['Customer Withdrew', 'Duplicate Claim', 'Wrong Product', 'Settled Outside'],
            'turnaround_days' => 7,
            'default_period' => 'No Warranty',
            'default_type' => 'Repair',
            'terms' => '',
        ];
        $vocab = [];
        foreach ($defaults as $k => $v) {
            $vocab[$k] = $this->settings->bizGet($biz, "warranty.{$biz}.{$k}", 'warranty.' . $k, $v);
        }

        return Inertia::render('Inventory/Warranty', [
            'claims' => $claims->through(fn ($c) => [
                'id' => $c->id, 'claim_no' => $c->claim_no, 'product_id' => $c->product_id,
                'product_name' => $c->product_id ? Product::find($c->product_id)?->name : null,
                'customer_name' => $c->customer_name, 'customer_phone' => $c->customer_phone,
                'serial_no' => $c->serial_no, 'invoice_no' => $c->invoice_no, 'issue' => $c->issue,
                'type' => $c->type, 'status' => $c->status, 'resolution' => $c->resolution,
                'reject_reason' => $c->reject_reason, 'cancel_reason' => $c->cancel_reason,
                'received_date' => $c->received_date, 'due_date' => $c->due_date, 'closed_date' => $c->closed_date,
                'overdue' => $c->due_date && $c->due_date < DhakaTime::today() && ! in_array($c->status, ['closed', 'rejected', 'cancelled'], true),
                'note' => $c->note,
            ]),
            'counts' => [
                'total' => WarrantyClaim::where('business_id', $biz)->count(),
                'open' => WarrantyClaim::where('business_id', $biz)->whereNotIn('status', ['closed', 'rejected', 'cancelled'])->count(),
                'overdue' => WarrantyClaim::where('business_id', $biz)->whereNotIn('status', ['closed', 'rejected', 'cancelled'])->whereNotNull('due_date')->where('due_date', '<', DhakaTime::today())->count(),
                'closed' => WarrantyClaim::where('business_id', $biz)->where('status', 'closed')->count(),
            ],
            'products' => Product::where('business_id', $biz)->orderBy('name')->get(['id', 'name', 'sku']),
            'vocab' => $vocab,
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function storeClaim(Request $request)
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('business_id', $biz)],
            'customer_name' => ['required', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'serial_no' => ['nullable', 'string', 'max:120'],
            'invoice_no' => ['nullable', 'string', 'max:120'],
            'issue' => ['required', 'string'],
            'type' => ['nullable', 'string', 'max:120'],
            'received_date' => ['nullable', 'date'],
        ]);
        $days = (int) $this->settings->bizGet($biz, "warranty.{$biz}.turnaround_days", 'warranty.turnaround_days', 7);
        $received = $data['received_date'] ?? DhakaTime::today();
        $count = WarrantyClaim::where('business_id', $biz)->count();
        WarrantyClaim::create(['business_id' => $biz,
            'claim_no' => 'WC-' . str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT),
            'status' => 'received', 'received_date' => $received,
            'due_date' => date('Y-m-d', strtotime($received . " +{$days} days")),
        ] + $data);

        return back()->with('success', __('Warranty claim created'));
    }

    public function updateClaim(Request $request, WarrantyClaim $claim)
    {
        abort_unless($claim->business_id === $this->biz($request), 403);
        $biz = $claim->business_id;
        // Y3-F9: a resolution is only ever one of the shop's own
        // vocabulary (Settings - Warranty), and closing requires one -
        // a claim used to close with an empty or nonsense resolution
        // ("Banana") because the field validated as a free string.
        $resolutions = (array) $this->settings->bizGet($biz, "warranty.{$biz}.resolutions", 'warranty.resolutions',
            ['Repaired', 'Replaced', 'Refunded', 'No Fault Found']);
        $data = $request->validate([
            'status' => ['required', 'string', 'in:received,in_repair,sent_to_supplier,back_from_supplier,ready_for_pickup,closed,rejected,cancelled'],
            'resolution' => ['nullable', 'string', 'max:120', 'required_if:status,closed', Rule::in($resolutions)],
            'reject_reason' => ['nullable', 'string', 'max:120'],
            'cancel_reason' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string'],
        ]);
        // Y3-F8: "Replaced" and "Refunded" are real-world outcomes, not
        // just labels - the replacement unit leaves the shelf and the
        // refunded money leaves the till. Apply the effect BEFORE the
        // claim row changes, so a refusal (no unit available, no
        // refundable amount, no finance account) leaves the claim
        // untouched instead of recording an outcome that never happened.
        if ($data['status'] === 'closed' && ($data['resolution'] ?? null) === 'Replaced') {
            try {
                $this->applyWarrantyReplacement($claim, $request->user());
            } catch (\RuntimeException $e) {
                return back()->with('error', $e->getMessage());
            }
        }
        $wasRefunded = $claim->status === 'closed' && $claim->resolution === 'Refunded';
        $willBeRefunded = $data['status'] === 'closed' && ($data['resolution'] ?? null) === 'Refunded';
        if ($wasRefunded && ! $willBeRefunded) {
            try {
                app(\App\Services\FinanceService::class)->voidWarrantyRefund($claim, $request->user());
            } catch (\RuntimeException $e) {
                return back()->with('error', $e->getMessage());
            }
        }
        if ($willBeRefunded) {
            try {
                app(\App\Services\FinanceService::class)->refundWarrantyClaim($claim, $request->user());
            } catch (\DomainException | \RuntimeException $e) {
                return back()->with('error', $e->getMessage());
            }
        }
        if (in_array($data['status'], ['closed', 'rejected', 'cancelled'], true)) {
            $data['closed_date'] = DhakaTime::today();
        } else {
            // Y3-F9: leaving a closed state (a reopened claim) clears
            // the date - an open claim must not carry one.
            $data['closed_date'] = null;
        }
        $claim->update($data);

        return back()->with('success', __('Claim updated'));
    }

    /**
     * Y3-F8: closing a claim as "Replaced" takes one unit of the
     * claimed product out of stock through StockService (ledger row
     * referencing the claim, branch sync included). Fires once per
     * claim - the ledger reference is the guard, so a reopen/re-close
     * never consumes a second unit for the same claim. StockService
     * refuses when no unit is available, with its translated floor
     * messages.
     */
    private function applyWarrantyReplacement(WarrantyClaim $claim, ?User $actor): void
    {
        $reference = 'WARRANTY-' . $claim->claim_no;
        if (StockLedger::where('business_id', $claim->business_id)->where('reference', $reference)->exists()) {
            return;
        }
        $product = $claim->product_id
            ? Product::where('business_id', $claim->business_id)->find($claim->product_id)
            : null;
        if (! $product) {
            throw new \RuntimeException(__('This claim has no product to take a replacement unit from.'));
        }
        $this->stock->adjust($product, -1, 'Warranty replacement', "Replacement for claim {$claim->claim_no}", $actor, $reference);
    }

    public function saveWarrantySettings(Request $request)
    {
        $data = $request->validate([
            // A list that is sent must hold real words: an emptied
            // resolutions list made every claim unclosable (closing
            // requires a vocabulary resolution), and nested values
            // were stored as vocabulary.
            'types' => ['array', 'min:1'], 'types.*' => ['string', 'max:120'],
            'resolutions' => ['array', 'min:1'], 'resolutions.*' => ['string', 'max:120'],
            'reject_reasons' => ['array', 'min:1'], 'reject_reasons.*' => ['string', 'max:120'],
            'cancel_reasons' => ['array', 'min:1'], 'cancel_reasons.*' => ['string', 'max:120'],
            'turnaround_days' => ['integer', 'min:1', 'max:90'],
            'default_period' => ['nullable', 'string', 'max:60'], 'default_type' => ['nullable', 'string', 'max:60'],
            'terms' => ['nullable', 'string'],
        ]);
        $biz = $this->biz($request);
        foreach (['types', 'resolutions', 'reject_reasons', 'cancel_reasons'] as $k) {
            if (isset($data[$k])) {
                $this->settings->set("warranty.{$biz}.{$k}", array_values(array_filter($data[$k])), $request->user()?->id);
            }
        }
        foreach (['default_period', 'default_type', 'terms'] as $k) {
            // array_key_exists, not isset: a cleared terms box arrives
            // as null and must actually clear the saved terms.
            if (array_key_exists($k, $data)) {
                $this->settings->set("warranty.{$biz}.{$k}", $data[$k] ?? '', $request->user()?->id);
            }
        }
        if (isset($data['turnaround_days'])) {
            $this->settings->set("warranty.{$biz}.turnaround_days", (int) $data['turnaround_days'], $request->user()?->id);
        }

        return back()->with('success', __('Warranty settings saved'));
    }
}
