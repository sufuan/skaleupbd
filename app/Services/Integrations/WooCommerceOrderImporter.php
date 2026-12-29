<?php

// Goes in: app/Services/Integrations/WooCommerceOrderImporter.php (new file).
// Converts a raw WooCommerce order payload into our system via the existing OrderService.
//
// Called by:
//   - ProcessWooWebhookJob (for inbound webhook events)
//   - WooReconciliationJob (for gap recovery during stage 7)
//
// Rules:
//   - Zero-points check happens BEFORE calling this. At zero points nothing is imported.
//   - Products are matched by external_id; unmatched products are stored with name + price as-is.
//   - An unmatched product NEVER blocks the order - it is imported with the name from WooCommerce.
//   - Phone numbers are normalised by OrderService (PhoneNormalizer) on the create path.
//   - Points are deducted by the token gate inside OrderService::create (unchanged).
//   - external_orders row is upserted with the WooCommerce order ID.
//   - The order's own created_at is the moment the customer placed it
//     on the Woo store (date_created_gmt) on EVERY path — webhook,
//     reconciliation and history alike (owner order 2026-12-09): the
//     books carry the order's real date, not the arrival date. Only
//     the order row syncs; the point ledger, activity log and stock
//     movements keep their real entry time.
//
// importHistoricalOrder() is the deliberate exception (owner order
// 2026-12-09): old orders the seller chose to bring in at connect time
// land as pure records — real Woo dates and totals, so the books
// reconcile — written directly, with NO point deduction, NO stock
// movement, NO notification and NO fraud check. That applies to EVERY
// imported old order, finished or still open: an open one (processing /
// on-hold) lands as Pending here, and only when the seller later
// approves it does the normal pipeline (stock reservation) take over.
// ImportWooHistoryJob routes all statuses through it.

namespace App\Services\Integrations;

use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class WooCommerceOrderImporter
{
    /**
     * The platform's KNOWN WooCommerce statuses, mapped to the workflow
     * status an order in that status lands as — shared by every import
     * path (live webhook, reconciliation sweep, history import).
     * Finished statuses land as their final state; still-open ones
     * (processing / on-hold / pending — and the custom 'call-confirmed',
     * a phone-confirmed order the store has not shipped yet) land as
     * Pending, the platform-wide Woo landing rule, and the seller
     * approves them from there; the custom 'shipping' (parcel already
     * with the courier) lands as Shipped.
     *
     * This table decides WHERE an order lands, never WHETHER it lands
     * (owner's standing no-filter rule, 2026-12-09): a status in
     * neither this table nor the connection's own map — any plugin's
     * invention, 'autosave', anything — still imports and lands as
     * Pending, with the raw status string recorded on the order's
     * external_orders row (last_seen_status).
     */
    // Owner-approved mapping defaults (2026-12-17): call-confirmed
    // lands Processing (Ready to Ship), on-hold lands On Hold,
    // failed lands Incomplete. Per-store seller mapping overrides.
    public const STATUS_MAP = WooStatusMappingService::DEFAULT_INBOUND_MAP;

    /** The history import's name for the shared known-status table. */
    public const HISTORICAL_STATUS_MAP = self::STATUS_MAP;

    /**
     * The workflow status a KNOWN Woo status maps to, or null when the
     * status is known to neither map. A connection's own stored entry
     * wins when it names a status; a stored null/empty value is "no
     * opinion", never an instruction to skip the order.
     */
    private function knownStatusTarget(string $wooStatus, array $statusMap): ?string
    {
        $stored = $statusMap[$wooStatus] ?? null;
        if (is_string($stored) && in_array($stored, WooStatusMappingService::OUR_STATUSES, true)) {
            return $stored;
        }

        return self::STATUS_MAP[$wooStatus] ?? null;
    }

    /**
     * The workflow status an incoming Woo status lands as on the live
     * path: its known mapping, or Pending for anything unknown — under
     * the no-filter rule an order is never skipped for its status.
     */
    private function statusTarget(string $wooStatus, array $statusMap): string
    {
        return $this->knownStatusTarget($wooStatus, $statusMap) ?? 'Pending';
    }

    public function __construct(
        private readonly IntegrationHost $host,
        private readonly OrderService $orders,
    ) {
    }

    /**
     * Reconcile Woo's money fields to its authoritative total.
     *
     * Woo's total is subtotal - discount + shipping + fees + tax,
     * while our order row must satisfy grand = subtotal - discount
     * + delivery_charge with discount <= subtotal. Copying
     * discount_total/shipping_total verbatim left the formula short
     * of (or past) the Woo total whenever a fee/tax line existed.
     * The difference is absorbed where it belongs: a higher Woo
     * total (fees/tax) rides on the delivery charge; a lower one
     * first deepens the discount (capped at the subtotal), then
     * trims the delivery charge. Returns [discount, delivery, grand].
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private function reconcileTotals(float $subtotal, array $wooOrder): array
    {
        $subtotal = max(0.0, round($subtotal, 2));
        $discount = min(max(0.0, (float) ($wooOrder['discount_total'] ?? 0)), $subtotal);
        $delivery = max(0.0, (float) ($wooOrder['shipping_total'] ?? 0));
        if (! isset($wooOrder['total']) || ! is_numeric($wooOrder['total'])) {
            return [$discount, $delivery, max(0.0, round($subtotal - $discount + $delivery, 2))];
        }
        $grand = max(0.0, round((float) $wooOrder['total'], 2));
        $diff = round($grand - ($subtotal - $discount + $delivery), 2);
        if ($diff > 0) {
            $delivery = round($delivery + $diff, 2);
        } elseif ($diff < 0) {
            $extraDiscount = min($subtotal - $discount, -$diff);
            $discount = round($discount + $extraDiscount, 2);
            $delivery = round(max(0.0, $delivery - (-$diff - $extraDiscount)), 2);
        }

        return [$discount, $delivery, $grand];
    }

    /**
     * Import (or update) one WooCommerce order into our system.
     *
     * @param  array  $statusMap  the connection's effective status map
     * @return int|null  our order id, or null only when the payload
     *                   carries no order id — an order is NEVER skipped
     *                   because of its status (owner's standing rule)
     */
    public function importOrder(IntegrationConnection $conn, array $wooOrder, array $statusMap): ?int
    {
        $wooId = (int) ($wooOrder['id'] ?? 0);
        $wooStatus = $this->wooStatus($wooOrder);

        if ($wooId === 0) {
            return null;
        }

        // --- Where the order lands: its known mapping, or Pending for
        // a status nobody has mapped yet. There is no status filter,
        // and an unknown status is never guessed into a workflow
        // state: it lands Pending, flagged Unmapped, and the seller
        // is told to map it (see flagUnmapped).
        $knownTarget = $this->knownStatusTarget($wooStatus, $statusMap);
        $ourStatus = $knownTarget ?? 'Pending';
        $unmapped = $knownTarget === null;

        // --- Check for existing order
        $existing = DB::table('external_orders')
            ->where('connection_id', $conn->id)
            ->where('external_order_id', (string) $wooId)
            ->first(['id', 'order_id']);

        if ($existing) {
            // Order already in our system: refresh the raw Woo status
            // we last saw and apply any mapped workflow move the update
            // carries (see syncExistingOrderStatus), then hand back the
            // known id.
            $this->syncExistingOrderStatus($conn, $existing, $wooStatus, $statusMap);

            return (int) $existing->order_id;
        }

        // --- Build products list (OrderService item shape)
        $items = $this->buildItems($conn, $wooOrder);

        // --- Build customer fields
        $billing = $wooOrder['billing'] ?? [];
        $customerName = trim(($billing['first_name'] ?? '').' '.($billing['last_name'] ?? ''));
        $customerPhone = (string) ($billing['phone'] ?? '');
        $address = trim(implode(', ', array_filter([
            $billing['address_1'] ?? '',
            $billing['address_2'] ?? '',
            $billing['city'] ?? '',
        ])));
        // Woo sends "state" on every payload, very often as an EMPTY
        // string (no states configured for the country) - a plain ??
        // chain keeps that empty string and throws the city away, so
        // the order landed with no district and every zone decision
        // (courier charge shown and committed) fell to Outside Dhaka
        // for a Dhaka customer. Take the first NON-EMPTY of the two.
        $district = '';
        foreach ([$billing['state'] ?? null, $billing['city'] ?? null] as $candidate) {
            if (trim((string) $candidate) !== '') {
                $district = trim((string) $candidate);
                break;
            }
        }

        [$wooDiscount, $wooDelivery] = $this->reconcileTotals(
            collect($items)->sum(fn ($i) => (float) $i['price'] * (int) $i['qty']),
            $wooOrder,
        );

        // --- Create through the real OrderService: fraud snapshot, stock,
        // activity log, notification and the point deduction all happen
        // there, exactly as for every other order source. The call throws
        // InsufficientTokensException when the shop cannot afford the
        // order; the caller (job) records that as a failed event.
        // On Hold is our processing sub-status, not a main status: the
        // order lands Pending (nothing reserved) wearing On Hold.
        $createStatus = $ourStatus === 'On Hold' ? 'Pending' : $ourStatus;
        $createPayload = [
            'customer_name' => $customerName ?: 'WooCommerce customer',
            'customer_phone' => $customerPhone,
            'customer_address' => $address ?: null,
            'district' => $district ?: null,
            'source' => 'WEB',
            'site' => $conn->site_url,
            'status' => $createStatus,
            'delivery_note' => (string) ($wooOrder['customer_note'] ?? '') ?: null,
            'discount' => $wooDiscount,
            'delivery_charge' => $wooDelivery,
            'external_ref' => 'woo:'.$wooId,
            'idempotency_key' => 'woo:'.$conn->id.':'.$wooId,
            'items' => $items,
        ];
        try {
            $order = $this->orders->create((int) $conn->business_id, $createPayload, null, 'WooCommerce');
        } catch (\Illuminate\Validation\ValidationException $e) {
            // A call-confirmed order lands Ready to Ship, which
            // reserves stock; if the shelf is short the create is
            // refused wholesale. Intake must never lose the order
            // (it already exists on the seller's site), so land it
            // Pending instead and say why on the order.
            if ($createStatus !== 'Processing') {
                throw $e;
            }
            $createPayload['status'] = 'Pending';
            $order = $this->orders->create((int) $conn->business_id, $createPayload, null, 'WooCommerce');
            $order->logActivity('system', 'WooCommerce status '.$wooStatus.' maps to Ready to Ship, but stock is short, so the order landed Pending. Approve it when stock arrives.', null);
        }
        if ($ourStatus === 'On Hold') {
            $order->forceFill(['processing_status' => 'On Hold'])->saveQuietly();
        }

        // --- Wear the Woo order's own date (owner order 2026-12-09).
        // OrderService::create stamps created_at = now; for an instant
        // webhook that is seconds out, but a reconciliation-swept or
        // otherwise delayed order would show its ARRIVAL date instead
        // of the day the customer actually ordered. Rewrite only the
        // order row's own timestamps to the Woo moment — the same
        // values importHistoricalOrder() writes — quietly, so no
        // observer or write-back path fires a second time. Everything
        // create() booked along the way (point ledger, activity log,
        // stock movements, approved_at) keeps its real entry time.
        $wooMoment = $this->wooCreatedAt($wooOrder);
        $order->forceFill([
            'created_at' => $wooMoment,
            'updated_at' => $wooMoment,
        ])->saveQuietly();

        // --- Record in external_orders. Loop prevention: last_pushed_status
        // always holds a WooCommerce status string (that is what
        // WooCommerceWriteBackService::push stores and isEcho compares
        // against), so seed it with the Woo status this order arrived in:
        // pushing that same status back is then correctly a no-op.
        // last_seen_status is the separate, inbound bookkeeping: the raw
        // Woo status this order currently carries on the store, refreshed
        // by every update (see syncExistingOrderStatus).
        $extRow = [
            'connection_id' => $conn->id,
            'external_order_id' => (string) $wooId,
            'order_id' => $order->id,
            // Nothing has been pushed yet. Seeding this with the
            // arriving status was the Shipped-never-sent bug: most
            // orders arrive 'processing' and Shipped also pushed
            // 'processing', so the push looked already-done.
            'last_pushed_status' => null,
            'last_pushed_at' => null,
            'last_seen_status' => $wooStatus,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('external_orders', 'status_unmapped')) {
            $extRow['status_unmapped'] = $unmapped;
        }
        DB::table('external_orders')->insertOrIgnore($extRow);

        if ($unmapped) {
            $this->flagUnmapped($conn, $wooStatus, $order->id);
        }

        return $order->id;
    }

    /**
     * Tell the seller once per unmapped Woo status that orders are
     * arriving in a status nobody mapped, so they can confirm the
     * mapping on the Connect page. A Work Inbox task, never a block:
     * the order itself already imported as Pending / kept its status.
     */
    private function flagUnmapped(IntegrationConnection $conn, string $wooStatus, ?int $orderId): void
    {
        try {
            $already = Schema::hasColumn('external_orders', 'status_unmapped')
                ? DB::table('external_orders')
                    ->where('connection_id', $conn->id)
                    ->where('last_seen_status', $wooStatus)
                    ->where('status_unmapped', true)
                    ->count()
                : 0;
            if ($already > 1) {
                return; // seller already told about this status
            }
            $this->host->workInboxTask(
                (int) $conn->business_id,
                'WooCommerce status not mapped: '.$wooStatus,
                'An order arrived from your WooCommerce store in the status "'.$wooStatus.'", which is not mapped yet. '
                .'It was imported safely and nothing was guessed. Open Storefront > Connect Website > WooCommerce, '
                .'find the status mapping section, choose what "'.$wooStatus.'" means here, and save.'
            );
        } catch (\Throwable) {
            // Telling the seller must never break intake.
        }
    }

    /**
     * Sync an update (order.updated webhook, or the reconciliation
     * sweep re-presenting a known order) onto an order we already hold.
     *
     * Two things happen, in order:
     *  1. The raw Woo status is ALWAYS refreshed on the external_orders
     *     row — the store's current word on the order, whatever it is,
     *     so the panel can show it and the books can be compared
     *     against the store's totals.
     *  2. When the new Woo status has a KNOWN mapping, the mapped
     *     workflow move is applied through OrderService::changeStatus —
     *     the exact routine a manual move uses, so stock finalises
     *     identically (a move to Shipped consumes the reservation and
     *     writes the ship_out ledger rows). The shop owner is the
     *     actor, the same convention AutoApproveService uses for
     *     system-driven moves.
     *
     * The guards keep a store update from ever damaging local truth:
     *  - an UNKNOWN status (no known mapping) touches only the raw
     *    status — the local workflow status is left exactly as it is;
     *  - a target of Pending is never applied: it would pull an order
     *    BACK out of Processing, and the seller's approval is ours to
     *    give, not the store's to revoke;
     *  - an order already Delivered, Cancelled or Returned is final
     *    here and never moves again on a store update;
     *  - moves run only forward through the pipeline (Shipped from
     *    Pending/Processing, Delivered from Pending/Processing/Shipped,
     *    Cancelled from Pending/Processing/Shipped).
     * Status updates never touch points: the single deduction happened
     * when the order first entered, and changeStatus does not charge.
     */
    private function syncExistingOrderStatus(IntegrationConnection $conn, object $existing, string $wooStatus, array $statusMap): void
    {
        $target = $this->knownStatusTarget($wooStatus, $statusMap);
        $unmapped = $target === null;

        $update = ['last_seen_status' => $wooStatus, 'updated_at' => now()];
        if (Schema::hasColumn('external_orders', 'status_unmapped')) {
            $update['status_unmapped'] = $unmapped;
        }
        DB::table('external_orders')->where('id', $existing->id)->update($update);

        if ($unmapped) {
            // Unknown status: keep the previous local status exactly
            // as it is, flag the order Unmapped and tell the seller.
            // Never guess a workflow move from a status nobody mapped.
            $this->flagUnmapped($conn, $wooStatus, (int) $existing->order_id);

            return;
        }

        $order = Order::where('business_id', (int) $conn->business_id)->find((int) $existing->order_id);
        if (! $order) {
            return;
        }

        // Final here: a store update never reopens these.
        if (in_array($order->status, ['Delivered', 'Cancelled', 'Returned'], true)) {
            return;
        }

        $owner = User::shopOwner((int) $conn->business_id);
        if (! $owner) {
            return;
        }
        $reason = 'WooCommerce status: '.$wooStatus;

        // On Hold is the processing sub-status: wear it without
        // moving the main status or touching the reservation.
        if ($target === 'On Hold') {
            if (in_array($order->status, ['Pending', 'Processing', 'Incomplete'], true)
                && $order->processing_status !== 'On Hold') {
                $order->forceFill(['processing_status' => 'On Hold'])->saveQuietly();
                $order->logActivity('system', 'Put On Hold by WooCommerce status: '.$wooStatus, $owner);
            }

            return;
        }

        // Already in the right group: never overwrite a finer local
        // state (e.g. a processing sub-status) with the mapped one.
        if ($order->status === $target) {
            if ($target === 'Processing' && $order->processing_status === 'On Hold') {
                $order->forceFill(['processing_status' => 'Processing'])->saveQuietly();
            }

            return;
        }

        // Ready to Ship from the store (call-confirmed) approves
        // through the normal approve path, reservation included.
        if ($target === 'Processing') {
            if (in_array($order->status, ['Pending', 'Incomplete'], true)) {
                try {
                    $this->orders->approve($order, $owner);
                } catch (\Illuminate\Validation\ValidationException) {
                    $order->logActivity('system', 'WooCommerce status '.$wooStatus.' maps to Ready to Ship, but stock is short, so the order stayed '.$order->status.'.', $owner);
                }
            }

            return;
        }

        // A Pending target never drags an approved order back; the
        // one safe move is Incomplete -> Pending (payment retried).
        if ($target === 'Pending') {
            if ($order->status === 'Incomplete') {
                $this->orders->changeStatus($order, 'Pending', $owner, $reason);
            }

            return;
        }

        $allowedFrom = [
            'Shipped'        => ['Pending', 'Processing'],
            'Delivered'      => ['Pending', 'Processing', 'Shipped'],
            'Cancelled'      => ['Pending', 'Processing', 'Shipped'],
            'Returned'       => ['Processing', 'Shipped', 'Pending Return'],
            'Incomplete'     => ['Pending', 'Processing'],
            'Pending Return' => ['Processing', 'Shipped'],
            'Pending Cancel' => ['Pending', 'Processing'],
            'Lost'           => ['Processing', 'Shipped'],
        ];
        if (! in_array($order->status, $allowedFrom[$target] ?? [], true)) {
            return;
        }

        $this->orders->changeStatus($order, $target, $owner, $reason);
    }

    /**
     * The Woo status slug of a payload. REST and webhook payloads carry
     * the bare slug ('shipping'); a payload that leaks the internal
     * WordPress post-status name ('wc-shipping') is normalised to the
     * same slug, so both spellings hit the same map entry.
     */
    private function wooStatus(array $wooOrder): string
    {
        $status = (string) ($wooOrder['status'] ?? '');

        return str_starts_with($status, 'wc-') ? substr($status, 3) : $status;
    }

    // ------------------------------------------------------------------ historical import

    /**
     * Import one old WooCommerce order as a historical record.
     *
     * The order row is written directly (never through OrderService::create):
     * these orders were placed, paid for and settled on the seller's own
     * site before the connection existed, so charging points for them or
     * moving stock for them would corrupt the very books the seller is
     * trying to reconcile. The row carries the Woo order's own creation
     * date and its authoritative total, and is registered in
     * external_orders exactly like a live import, so webhooks and the
     * reconciliation sweep never bring it in a second time.
     *
     * @return int|null  our order id, or null only when the payload has
     *                   no order id — like the live path, the history
     *                   import takes EVERY status (the no-filter rule):
     *                   a known status lands at its mapping, anything
     *                   else lands as a Pending record.
     */
    public function importHistoricalOrder(IntegrationConnection $conn, array $wooOrder): ?int
    {
        $wooId = (int) ($wooOrder['id'] ?? 0);
        $wooStatus = $this->wooStatus($wooOrder);

        if ($wooId === 0) {
            return null;
        }

        $knownTarget = $this->knownStatusTarget(
            $wooStatus,
            WooStatusMappingService::effectiveInboundMap($conn->woo_status_map)
        );
        $ourStatus = $knownTarget ?? 'Pending';
        $unmapped = $knownTarget === null;

        // --- Already here? Refresh the raw status (the store's current
        // word, as on the live path) and hand back the known id, like
        // importOrder().
        $existing = DB::table('external_orders')
            ->where('connection_id', $conn->id)
            ->where('external_order_id', (string) $wooId)
            ->first(['id', 'order_id']);

        if ($existing) {
            DB::table('external_orders')->where('id', $existing->id)->update([
                'last_seen_status' => $wooStatus,
                'updated_at' => now(),
            ]);

            return (int) $existing->order_id;
        }

        $businessId = (int) $conn->business_id;
        $items = $this->buildItems($conn, $wooOrder);

        // --- Customer fields: the same extraction as importOrder().
        $billing = $wooOrder['billing'] ?? [];
        $customerName = trim(($billing['first_name'] ?? '').' '.($billing['last_name'] ?? ''));
        $customerPhone = (string) ($billing['phone'] ?? '');
        $address = trim(implode(', ', array_filter([
            $billing['address_1'] ?? '',
            $billing['address_2'] ?? '',
            $billing['city'] ?? '',
        ])));
        $district = '';
        foreach ([$billing['state'] ?? null, $billing['city'] ?? null] as $candidate) {
            if (trim((string) $candidate) !== '') {
                $district = trim((string) $candidate);
                break;
            }
        }

        $phone = PhoneNormalizer::normalize($customerPhone);
        $customer = $this->orders->customerFor($businessId, $phone, [
            'name' => $customerName ?: null,
            'address' => $address ?: null,
            'district' => $district ?: null,
        ]);

        // --- The Woo order's own moment, kept as the record's date so
        // daily/monthly reports place it in the period it belongs to.
        $createdAt = $this->wooCreatedAt($wooOrder);

        $subtotal = collect($items)->sum(fn ($i) => (float) $i['price'] * (int) $i['qty']);
        // Same reconciliation as the live path: the stored row must
        // satisfy subtotal - discount + delivery = Woo's total.
        [$wooDiscount, $wooDelivery, $grandTotal] = $this->reconcileTotals($subtotal, $wooOrder);

        // Line costs mirror OrderService::create's shape: the matched
        // product's recorded cost, else 0. No stock is read or moved.
        $costs = Product::where('business_id', $businessId)
            ->whereIn('id', collect($items)->pluck('product_id')->filter()->unique()->all())
            ->pluck('cost', 'id');

        $order = DB::transaction(function () use (
            $conn, $businessId, $items, $customer, $customerName, $phone, $address, $district,
            $wooOrder, $wooId, $wooStatus, $ourStatus, $unmapped, $createdAt, $subtotal, $grandTotal, $wooDiscount, $wooDelivery, $costs
        ) {
            $order = Order::create([
                'business_id' => $businessId,
                'invoice_no' => $this->orders->nextInvoice($businessId),
                'success_token' => Str::random(48),
                'customer_id' => $customer->id,
                'customer_name' => $customerName ?: $customer->name ?: 'WooCommerce customer',
                'customer_phone' => $phone,
                'customer_email' => null,
                'customer_address' => $address ?: null,
                'district' => $district ?: null,
                'area' => null,
                'source' => 'WEB',
                'site' => $conn->site_url,
                // Pre-connect history: imported for the record and the
                // dashboard summary card, never counted in the main
                // dashboard/report numbers (owner order 2026-12-10).
                'is_history' => true,
                // On Hold wears as the processing sub-status on a
                // Pending record, same as the live path.
                'status' => $ourStatus === 'On Hold' ? 'Pending' : $ourStatus,
                'processing_status' => $ourStatus === 'On Hold' ? 'On Hold' : null,
                // A delivered (or already-shipping) historical order
                // entered the pipeline on the Woo store; stamp the
                // approval moment with the order's own date, like
                // OrderService::create stamps approved_at for pipeline
                // statuses.
                'approved_at' => in_array($ourStatus, ['Delivered', 'Shipped', 'Processing'], true) ? $createdAt : null,
                'delivered_at' => $ourStatus === 'Delivered'
                    ? (! empty($wooOrder['date_completed_gmt'])
                        ? Carbon::parse((string) $wooOrder['date_completed_gmt'], 'UTC')
                        : $createdAt)
                    : null,
                'delivery_note' => (string) ($wooOrder['customer_note'] ?? '') ?: null,
                'tags' => [],
                'payment_method' => ($wooOrder['payment_method'] ?? '') === 'cod'
                    ? 'COD'
                    : ((string) ($wooOrder['payment_method_title'] ?? '') ?: 'COD'),
                'subtotal' => $subtotal,
                'discount' => $wooDiscount,
                'delivery_charge' => $wooDelivery,
                // A delivered order's money was collected on the Woo
                // side; record it as fully advanced so due reads zero.
                'advance' => $ourStatus === 'Delivered' ? $grandTotal : 0,
                'grand_total' => $grandTotal,
                'external_ref' => 'woo:'.$wooId,
                'idempotency_key' => 'woo:'.$conn->id.':'.$wooId,
                'attachments' => [],
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            foreach ($items as $i) {
                $order->items()->create([
                    'product_id' => $i['product_id'],
                    'name' => $i['name'],
                    'sku' => $i['sku'],
                    'variant_id' => $i['variant_id'] ?? null,
                    'variant_name' => $i['variant_name'] ?? null,
                    'qty' => $i['qty'],
                    'price' => $i['price'],
                    'cost' => $i['product_id'] ? (float) ($costs[$i['product_id']] ?? 0) : 0,
                ]);
            }

            // Same registration as importOrder(): last_pushed_status is
            // seeded with the arriving Woo status so the write-back path
            // treats any later push of that status as an echo (no-op),
            // and last_seen_status records the raw status the record
            // arrived in.
            $extRow = [
                'connection_id' => $conn->id,
                'external_order_id' => (string) $wooId,
                'order_id' => $order->id,
                'last_pushed_status' => null,
                'last_pushed_at' => null,
                'last_seen_status' => $wooStatus,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('external_orders', 'status_unmapped')) {
                // Flagged for the mapping screen; no seller task here,
                // a history import must not flood the inbox.
                $extRow['status_unmapped'] = $unmapped;
            }
            DB::table('external_orders')->insertOrIgnore($extRow);

            return $order;
        });

        return $order->id;
    }

    // ------------------------------------------------------------------ the order's date

    /**
     * The moment the customer placed the order on the Woo store, as an
     * absolute UTC moment — the value every import path stamps as the
     * order's created_at (owner order 2026-12-09: our books carry the
     * order's real date, not the moment it arrived here).
     *
     * The source is date_created_gmt ONLY: Woo sends it as a naive
     * ISO string that is GMT by definition, so it is parsed AS UTC
     * (the app's storage timezone — display code converts to
     * Asia/Dhaka at render). The store-local date_created string is
     * never used: parsing it naively would shift the moment by the
     * store's UTC offset. An offset/Z suffix, if a payload carries
     * one, is honoured by the parser over the UTC argument.
     *
     * Guard rails: a missing or unparseable value falls back to now,
     * and a moment more than 5 minutes in the future (a mis-set store
     * clock) is clamped to now, so an imported order can never be
     * future-dated into a later day's dashboard figures.
     */
    private function wooCreatedAt(array $wooOrder): Carbon
    {
        $now = now();

        if (empty($wooOrder['date_created_gmt'])) {
            return $now;
        }

        try {
            $moment = Carbon::parse((string) $wooOrder['date_created_gmt'], 'UTC');
        } catch (\Throwable) {
            return $now;
        }

        return $moment->greaterThan($now->copy()->addMinutes(5)) ? $now : $moment;
    }

    // ------------------------------------------------------------------ product matching

    private function buildItems(IntegrationConnection $conn, array $wooOrder): array
    {
        $items = [];
        $provisioner = app(WooProductProvisioner::class);

        foreach ($wooOrder['line_items'] ?? [] as $item) {
            $wooProductId = (int) ($item['product_id'] ?? 0);
            $wooVariationId = (int) ($item['variation_id'] ?? 0);
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $price = max(0.0, (float) ($item['subtotal'] ?? 0)) / max(1, $quantity);
            $sku = (string) ($item['sku'] ?? '');
            $name = (string) ($item['name'] ?? 'Unknown product');

            // Try to find a matched local product via external_products.
            $hasVariantColumn = Schema::hasColumn('external_products', 'variant_id');
            $ext = DB::table('external_products')
                ->where('connection_id', $conn->id)
                ->where('external_id', (string) $wooProductId)
                ->where('external_variation_id', $wooVariationId > 0 ? (string) $wooVariationId : '')
                ->where('state', 'matched')
                ->first(array_filter(['id', 'product_id', 'sku', $hasVariantColumn ? 'variant_id' : null]));

            if ($ext && $ext->product_id) {
                // Backfill missing product photo immediately from the Woo
                // order line item's image payload if Inventory has no photo yet.
                if ($localProduct = Product::where('business_id', (int) $conn->business_id)->find((int) $ext->product_id)) {
                    $provisioner->hydrateFromOrderLineItem($localProduct, $item);
                }

                // Matched: use our product id. A variation line must land
                // on the VARIANT (R4): its id goes on the order line, so
                // the create-time reservation and every later stock move
                // use the variant's pool - the old code passed only the
                // product, and the reservation was taken against the
                // parent's (usually empty) row.
                $variant = $wooVariationId > 0
                    ? $this->resolveVariant($conn, $ext, $sku, $name, $hasVariantColumn)
                    : null;
                $items[] = [
                    'product_id' => $ext->product_id,
                    'variant_id' => $variant?->id,
                    'variant_name' => $variant?->name,
                    'name' => $name,
                    'sku' => $sku ?: $ext->sku,
                    'qty' => $quantity,
                    'price' => $price,
                ];
            } elseif ($wooProductId > 0) {
                // Owner order (2026-12-29): if a Woo order arrives for a
                // product not yet in Inventory/external_products, provision
                // and link it in Inventory automatically WITH its line-item
                // photo. Only bind product_id onto this order line if local
                // stock covers the line (order payloads carry no stock count,
                // so a newly-provisioned 0-stock item must never block
                // call-confirmed / approval of an order that already exists
                // on the seller's store).
                $provisionedId = $provisioner->provisionFromOrderLineItem($conn, $item);
                $bindProductId = null;
                if ($provisionedId) {
                    $provProd = Product::where('business_id', (int) $conn->business_id)->find($provisionedId);
                    if ($provProd && $provProd->available() >= $quantity) {
                        $bindProductId = $provisionedId;
                    }
                }
                $items[] = [
                    'product_id' => $bindProductId,
                    'name' => $name,
                    'sku' => $sku ?: ($provisionedId ? 'WOO-'.$wooProductId : null),
                    'qty' => $quantity,
                    'price' => $price,
                ];
            } else {
                // Unmatched ad-hoc line item (no product_id on Woo): never blocks order.
                $items[] = [
                    'product_id' => null,
                    'name' => $name,
                    'sku' => $sku ?: null,
                    'qty' => $quantity,
                    'price' => $price,
                ];
            }
        }

        return $items;
    }

    /**
     * The local variant a matched Woo variation line refers to: the
     * mapping's remembered variant_id first, then the variant carrying
     * the line's (or mapping's) SKU, then the variant named by the
     * line name's suffix after the product name ("Shirt - Size XL").
     * A resolved variant is remembered back onto the mapping row, so
     * the stock push and later imports resolve the same way (R4/R2).
     */
    private function resolveVariant(IntegrationConnection $conn, object $ext, string $lineSku, string $lineName, bool $hasVariantColumn): ?ProductVariant
    {
        $product = Product::where('business_id', $conn->business_id)->find($ext->product_id);
        if (! $product) {
            return null;
        }
        $variant = null;
        if ($hasVariantColumn && ! empty($ext->variant_id)) {
            $variant = $product->variants()->find((int) $ext->variant_id);
        }
        $sku = $lineSku !== '' ? $lineSku : (string) ($ext->sku ?? '');
        if (! $variant && $sku !== '') {
            $variant = $product->variants()->where('sku', $sku)->first();
        }
        if (! $variant && $lineName !== '' && str_starts_with($lineName, $product->name)) {
            $suffix = trim(substr($lineName, strlen($product->name)), " \t\n\r\0\x0B-–—");
            if ($suffix !== '') {
                $variant = $product->variants()->where('name', $suffix)->first();
            }
        }
        if ($variant && $hasVariantColumn && (int) ($ext->variant_id ?? 0) !== (int) $variant->id) {
            DB::table('external_products')->where('id', $ext->id)
                ->update(['variant_id' => $variant->id, 'updated_at' => now()]);
        }

        return $variant;
    }
}
