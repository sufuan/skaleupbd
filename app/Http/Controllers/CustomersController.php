<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Support\DhakaTime;
use App\Models\CustomerUpload;
use App\Models\IpPhoneBlock;
use App\Models\Order;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M7 Customers (seller-facing): the logged-in seller's own customers —
 * the people who buy from their shop.
 */
class CustomersController extends Controller
{
    private function bizId(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /**
     * Order figures for MANY customers in ONE grouped query. The old
     * per-customer version ran five queries a row, so a live shop with
     * 1,324 customers paid roughly 6,600 queries for one list page
     * (the design filters segments client-side over the whole list,
     * so the server must hand it the whole list - cheaply).
     *
     * One definition everywhere (same as SuccessRateService and the
     * Customer Report): success is decided outcomes only — a customer
     * whose parcels are still in transit has NO rate yet, not 0%.
     * Spent is Delivered-only — the settled definition, identical to
     * Customer::lifetimeValue(), the inbox customer pane and the
     * Customer Report's "spent". "returned" rides along explicitly:
     * the redesign falls back to orders-minus-delivered when it is
     * absent, which read every Pending/Cancelled parcel as returned
     * and painted good customers Risky. "due" is the POS counter due
     * (Delivered POS sales not yet paid in full - the exact
     * definition behind the POS list's total_due); a delivered COD
     * parcel was collected by the courier, it is not money the
     * customer owes the shop. Last order is the newest ORDER DATE,
     * not the newest id - an imported old Woo order gets a fresh id.
     *
     * @param  iterable<int>  $ids
     * @return array<int, array>
     */
    private function aggregatesFor(int $bizId, iterable $ids): array
    {
        $ids = collect($ids)->map(fn ($i) => (int) $i)->all();
        $blank = ['orders' => 0, 'delivered' => 0, 'returned' => 0, 'success_rate' => null,
            'spent' => 0.0, 'due' => 0.0, 'last_order' => null];
        $out = array_fill_keys($ids, $blank);
        if ($ids === []) {
            return $out;
        }
        $rows = Order::where('business_id', $bizId)->whereIn('customer_id', $ids)
            ->groupBy('customer_id')
            ->selectRaw("customer_id, COUNT(*) as orders_c,
                SUM(CASE WHEN status = 'Delivered' THEN 1 ELSE 0 END) as delivered_c,
                SUM(CASE WHEN status = 'Returned' THEN 1 ELSE 0 END) as returned_c,
                SUM(CASE WHEN status = 'Delivered' THEN grand_total ELSE 0 END) as spent_s,
                SUM(CASE WHEN status = 'Delivered' AND source = 'POS' AND grand_total > advance
                    THEN grand_total - advance ELSE 0 END) as due_s,
                MAX(created_at) as last_at")
            ->get();
        foreach ($rows as $r) {
            $delivered = (int) $r->delivered_c;
            $returned = (int) $r->returned_c;
            $outcomes = $delivered + $returned;
            $out[(int) $r->customer_id] = [
                'orders' => (int) $r->orders_c,
                'delivered' => $delivered,
                'returned' => $returned,
                'success_rate' => $outcomes > 0 ? (int) round($delivered / $outcomes * 100) : null,
                'spent' => round((float) $r->spent_s, 2),
                'due' => round((float) $r->due_s, 2),
                'last_order' => DhakaTime::fmt($r->last_at, 'd M Y'),
            ];
        }

        return $out;
    }

    private function aggregates(int $bizId, Customer $c): array
    {
        return $this->aggregatesFor($bizId, [$c->id])[$c->id];
    }

    /** An active (unexpired) phone block - the SuccessRateService test. */
    private function phoneBlocked(int $bizId, string $phone): bool
    {
        return IpPhoneBlock::where('business_id', $bizId)->where('type', 'phone')->where('value', $phone)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
    }

    public function index(Request $request): Response
    {
        $bizId = $this->bizId($request);
        $q = trim((string) $request->query('q', ''));
        // The design filters as you type over name, phone, address and
        // district, then Enter re-asks the server: the server must
        // search the SAME fields or the rows on screen vanish on
        // Enter. A phone typed +880... / 880... / without the leading
        // 0 still finds the canonical 01... row, and LIKE wildcards
        // typed in the box are text, never a match-everything pattern.
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
        $digits = \App\Services\PhoneNormalizer::normalize($q);
        $customers = Customer::where('business_id', $bizId)
            // The anonymous POS walk-in aggregate (empty phone, every
            // nameless counter sale in one row) is not a customer: it
            // sat at the top of the list as the shop's best buyer and
            // bent TOTAL / AOV / CLV.
            ->where('phone', '!=', '')
            ->when($q !== '', fn ($x) => $x->where(function ($w) use ($like, $digits) {
                foreach (['name', 'phone', 'address', 'district'] as $col) {
                    $w->orWhereRaw("{$col} LIKE ? ESCAPE '!'", [$like]);
                }
                if (strlen($digits) >= 3) {
                    $w->orWhere('phone', 'like', '%'.$digits.'%');
                }
            }))
            // Sort by the figure the list actually displays: TOTAL SPENT,
            // Delivered-only (the same sum aggregates() returns per row,
            // and the same definition as the profile page, the inbox pane
            // and the Customer Report).
            ->withSum(['orders as spent_live' => fn ($x) => $x->where('status', 'Delivered')], 'grand_total')
            ->orderByRaw('COALESCE(spent_live, 0) DESC')->orderBy('phone')->get();
        $agg = $this->aggregatesFor($bizId, $customers->pluck('id'));
        $rows = $customers->map(fn ($c) => array_merge([
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'address' => $c->address,
            'district' => $c->district, 'blacklisted' => (bool) $c->is_blacklisted,
        ], $agg[$c->id]))->all();

        // S-F10 + X2.3: all three stat cards describe ONE scope - the
        // customers the list is showing (the filtered set; unfiltered
        // that is the whole shop) - and the order figures use the one
        // settled definition, Delivered orders only, identical to the
        // rows, Customer::lifetimeValue(), the inbox pane and the
        // Customer Report. The old cards mixed scopes under a search
        // (CLV divided the shop's whole revenue by the filtered count)
        // and counted booked value the rows did not show.
        $filteredOrders = Order::where('business_id', $bizId)
            ->whereIn('customer_id', $customers->pluck('id'))
            ->where('status', 'Delivered');
        $filteredCount = (clone $filteredOrders)->count();
        $filteredSum = (float) (clone $filteredOrders)->sum('grand_total');

        return Inertia::render('Customers/Index', [
            'customers' => $rows,
            'q' => $q,
            'stats' => [
                'total' => $customers->count(),
                'aov' => $filteredCount > 0 ? (int) round($filteredSum / $filteredCount) : 0,
                'clv' => $customers->count() > 0 ? (int) round($filteredSum / $customers->count()) : 0,
            ],
        ]);
    }

    public function show(Request $request, Customer $customer): Response
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        // The history list shows the latest 50; the true count rides
        // along so the page can say when it is partial (Hunt Z2-4 — the
        // card above counts all of them, the list silently stopped).
        $ordersTotal = Order::where('business_id', $customer->business_id)->where('customer_id', $customer->id)->count();
        $orders = Order::where('business_id', $customer->business_id)->where('customer_id', $customer->id)
            // Newest order DATE first: an imported old order carries a
            // fresh id and must not jump ahead of this week's parcels.
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()
            ->map(fn ($o) => [
                'id' => $o->id, 'invoice' => $o->invoice_no, 'status' => $o->status,
                'total' => (float) $o->grand_total, 'date' => DhakaTime::fmt($o->created_at, 'd M Y'),
            ])->all();

        return Inertia::render('Customers/Show', [
            'customer' => array_merge([
                'id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone,
                'email' => $customer->email, 'address' => $customer->address, 'district' => $customer->district,
                'area' => $customer->area, 'blacklisted' => (bool) $customer->is_blacklisted,
                'since' => DhakaTime::fmt($customer->created_at, 'd M Y'),
            ], $this->aggregates($customer->business_id, $customer)),
            'orders' => $orders,
            'ordersTotal' => $ordersTotal,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:400'],
            'district' => ['nullable', 'string', 'max:80'],
        ]);
        // A field error as well as the toast: a bare flash still counts
        // as Inertia success, so the design modal closed and wiped the
        // form over a refusal the seller then had to retype from zero.
        if (! \App\Services\PhoneNormalizer::isValid($data['phone'])) {
            $msg = __('Enter a valid mobile number (01XXXXXXXXX)');

            return back()->withErrors(['phone' => $msg])->with('error', $msg)->withInput();
        }
        // S-F5: store the number in the ONE canonical form every other
        // path keys on (order intake, block list): 01XXXXXXXXX. Saving
        // the raw input ("+880 1799-998888") made the duplicate check
        // miss the same person typed nationally, and order intake then
        // linked orders to a second row while this one sat orphaned.
        $data['phone'] = \App\Services\PhoneNormalizer::normalize($data['phone']);
        $exists = Customer::where('business_id', $this->bizId($request))->where('phone', $data['phone'])->exists();
        if ($exists) {
            $msg = __('A customer with this phone number already exists');

            return back()->withErrors(['phone' => $msg])->with('error', $msg)->withInput();
        }
        // A phone already on the Block List arrives blocked, never clean.
        Customer::create($data + ['business_id' => $this->bizId($request),
            'is_blacklisted' => $this->phoneBlocked($this->bizId($request), $data['phone'])]);

        return back()->with('success', __('Customer added'));
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:400'],
            'district' => ['nullable', 'string', 'max:80'],
            'area' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:120'],
        ]);
        $customer->update($data);

        return back()->with('success', __('Customer saved'));
    }

    public function destroy(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        if (Order::where('customer_id', $customer->id)->exists()) {
            return back()->with('error', __('This customer has orders - they cannot be deleted'));
        }
        $customer->delete();

        return redirect()->route('customers.index')->with('success', __('Customer deleted'));
    }

    public function toggleBlacklist(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        $customer->update(['is_blacklisted' => ! $customer->is_blacklisted]);
        // The page promises "flagged in Order Review and Block List",
        // but the Block List reads ip_phone_blocks only - flipping the
        // customer flag alone never showed there, and unblocking here
        // left an active phone block behind, so the customer stayed
        // blocked in every fraud check. Keep the two records in step,
        // the same pairing the order page and Block List already write.
        if ($customer->is_blacklisted) {
            $block = IpPhoneBlock::firstOrNew([
                'business_id' => $customer->business_id, 'type' => 'phone', 'value' => $customer->phone,
            ]);
            $block->reason = $block->reason ?: __('Blocked from the customer page');
            $block->added_by = $block->added_by ?: $request->user()->name;
            $block->expires_at = null; // re-blocking an expired entry makes it active again
            $block->save();
        } else {
            IpPhoneBlock::where('business_id', $customer->business_id)
                ->where('type', 'phone')->where('value', $customer->phone)->delete();
        }

        return back()->with('success', $customer->is_blacklisted ? __('Customer blocked') : __('Customer unblocked'));
    }

    public function upload(Request $request): Response
    {
        return Inertia::render('Customers/Upload', [
            'history' => CustomerUpload::where('business_id', $this->bizId($request))->latest('id')->limit(20)->get()
                ->map(fn ($u) => ['id' => $u->id, 'file' => $u->file_name, 'imported' => (int) $u->imported, 'skipped' => (int) $u->skipped, 'status' => $u->status, 'date' => DhakaTime::fmt($u->created_at, 'd M Y')])->all(),
        ]);
    }

    public function uploadStore(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $file = $request->file('file');
        $bizId = $this->bizId($request);
        $imported = 0;
        $skipped = 0;
        $handle = fopen($file->getRealPath(), 'r');
        // One read of what the shop already has, not a query a row.
        $known = Customer::where('business_id', $bizId)->pluck('phone')->flip()->all();
        $blockedPhones = IpPhoneBlock::where('business_id', $bizId)->where('type', 'phone')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('value')->flip()->all();
        // The design preview maps the header it was given - Name, Phone,
        // Address, District, in any order, English or Bangla - and shows
        // the seller those exact rows. The old import read fixed columns
        // 0-2 only: the district the preview displayed was silently
        // dropped, and a reordered file the preview called valid landed
        // as garbage or nothing. Same mapping here as in the preview.
        $cols = ['name' => 0, 'phone' => 1, 'address' => 2, 'district' => 3];
        $first = true;
        while (($row = fgetcsv($handle)) !== false) {
            $row = array_map(fn ($v) => trim((string) $v), $row);
            if ($first && isset($row[0])) {
                $row[0] = ltrim($row[0], "\xEF\xBB\xBF"); // Excel BOM
            }
            if (implode('', $row) === '') {
                continue; // a blank line is not a skipped customer
            }
            if ($first) {
                $first = false;
                $lower = array_map(fn ($v) => mb_strtolower($v), $row);
                $has = fn (array $keys) => collect($lower)->contains(fn ($c) => collect($keys)->contains(fn ($k) => str_contains($c, $k)));
                if ($has(['name', 'নাম']) && $has(['phone', 'mobile', 'ফোন'])) {
                    foreach (['name' => ['name', 'customer', 'নাম'], 'phone' => ['phone', 'mobile', 'ফোন', 'মোবাইল'],
                        'address' => ['address', 'ঠিকানা'], 'district' => ['district', 'city', 'জেলা']] as $field => $keys) {
                        foreach ($lower as $i => $c) {
                            if (collect($keys)->contains(fn ($k) => str_contains($c, $k))) {
                                $cols[$field] = $i;
                                break;
                            }
                        }
                    }
                    continue; // header row
                }
            }
            $name = $row[$cols['name']] ?? '';
            // S-F5: the same canonical normalization as manual entry
            // and order intake - the old code only stripped spaces, so
            // an imported "+880..." number never matched the person.
            $phone = \App\Services\PhoneNormalizer::normalize($row[$cols['phone']] ?? '');
            $address = ($row[$cols['address']] ?? '') ?: null;
            $district = ($row[$cols['district']] ?? '') ?: null;
            if ($phone === '' || $name === '') {
                $skipped++;
                continue;
            }
            // Same BD mobile rule the order form enforces - an invalid
            // number is skipped and counted, never imported (junk numbers
            // poison fraud checks and SMS sends later).
            if (! \App\Services\PhoneNormalizer::isValid($phone)) {
                $skipped++;
                continue;
            }
            if (isset($known[$phone])) {
                $skipped++; // already in the shop, or earlier in this file
                continue;
            }
            // Column limits, not a strict-mode 500 halfway through a file.
            Customer::create(['business_id' => $bizId, 'name' => mb_substr($name, 0, 255),
                'phone' => $phone, 'address' => $address,
                'district' => $district ? mb_substr($district, 0, 255) : null,
                'is_blacklisted' => isset($blockedPhones[$phone])]);
            $known[$phone] = true;
            $imported++;
        }
        fclose($handle);
        CustomerUpload::create([
            'business_id' => $bizId, 'file_name' => $file->getClientOriginalName(),
            'imported' => $imported, 'skipped' => $skipped, 'status' => 'Done',
        ]);

        return back()->with('success', __('Imported :imported customers, skipped :skipped', ['imported' => $imported, 'skipped' => $skipped]));
    }

    public function sampleCsv(): HttpResponse
    {
        $csv = "Name,Phone,Address,District\nRahim Uddin,01712345678,\"House 5, Dhanmondi\",Dhaka\nSharmin Akter,01898765432,\"Mirpur 10\",Dhaka\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="customers-sample.csv"',
        ]);
    }
}
