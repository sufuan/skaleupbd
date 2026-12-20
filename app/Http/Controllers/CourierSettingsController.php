<?php

namespace App\Http\Controllers;

use App\Models\CourierAssignmentRule;
use App\Models\CourierMethod;
use App\Models\CourierPickupStore;
use App\Models\Order;
use App\Services\Couriers\DriverFactory;
use Illuminate\Http\Request;

class CourierSettingsController extends Controller
{
    /** Couriers whose drivers honour a 'sandbox' credential flag (test server). */
    private const SANDBOX_TYPES = ['PATHAO', 'CARRYBEE', 'REDX'];

    private function businessId(Request $request): int
    {
        $biz = \App\Support\ShopContext::id($request);
        // Every endpoint in this controller writes courier rows for one
        // shop. With no shop in scope (a platform admin outside
        // view-as) the old code created business_id 0 rows - refuse
        // before anything touches the database.
        abort_if($biz <= 0, 403, 'These settings belong to a shop. Sign in as a shop user to change them.');

        return $biz;
    }

    /**
     * Masked view of a method for the Settings page — secrets never
     * leave the server. In view-as-seller (ধাপ ৩, $redact) the whole
     * credentials block is redacted wholesale: no last-two-chars
     * masked suffix and no clear non-secret values either - a
     * read-only support view needs set/not-set only.
     */
    public static function methodView(CourierMethod $m, bool $redact = false): array
    {
        $secretKeys = ['api_key', 'api_secret', 'client_secret', 'password', 'account_password', 'access_token', 'webhook_token', 'webhook_secret', 'client_context', 'webhook_integration_pending_at'];
        $creds = [];
        foreach (($m->credentials ?? []) as $k => $v) {
            $isSecret = in_array($k, $secretKeys, true);
            $creds[$k] = [
                'set' => filled($v),
                'masked' => ! $redact && filled($v) ? '••••' . substr((string) $v, -2) : '',
                'value' => $redact || $isSecret ? null : (string) $v,
            ];
        }

        return [
            'id' => $m->id,
            'name' => $m->name,
            'courier_type' => $m->courier_type,
            'label' => $m->label(),
            'class' => $m->courierClass(),
            'booking_mode' => $m->bookingMode(),
            'is_active' => $m->is_active,
            'is_default' => $m->is_default,
            'is_preferred' => $m->is_preferred,
            'sandbox' => ! empty(($m->credentials ?? [])['sandbox']),
            // Automatic status updates no longer depend on a webhook
            // secret: a scheduled sweep pulls every in-flight parcel's
            // status from the courier's own API (owner order
            // 2026-12-10 - the seller must never have to sync a secret
            // between two panels). The secret stays as an optional
            // instant-webhook credential, so this warning is retired.
            'webhook_unverified' => false,
            'charge_inside_dhaka' => (float) $m->charge_inside_dhaka,
            'charge_outside_dhaka' => (float) $m->charge_outside_dhaka,
            'default_shipping_note' => $m->default_shipping_note,
            'webhook_url' => $m->webhook_url,
            'credentials' => $creds,
            'stores' => $m->pickupStores->map(fn ($s) => ['id' => $s->id, 'store_id' => $s->store_id, 'name' => $s->name, 'is_default' => $s->is_default])->all(),
        ];
    }

    /** Credential keys whose values must never land in the Change History in plain text. */
    private const HISTORY_SECRET_KEYS = ['api_key', 'api_secret', 'client_secret', 'password', 'account_password', 'access_token', 'webhook_token', 'webhook_secret', 'client_context', 'webhook_integration_pending_at'];

    /** History-safe snapshot of a courier connection: secret credential values are replaced by a set/empty marker. */
    private function courierSnapshot(CourierMethod $m): array
    {
        $creds = [];
        foreach (($m->credentials ?? []) as $k => $v) {
            $creds[$k] = in_array($k, self::HISTORY_SECRET_KEYS, true) ? (filled($v) ? 'set' : '') : $v;
        }

        return [
            'name' => $m->name,
            'courier_type' => $m->courier_type,
            'charge_inside_dhaka' => (float) $m->charge_inside_dhaka,
            'charge_outside_dhaka' => (float) $m->charge_outside_dhaka,
            'default_shipping_note' => $m->default_shipping_note,
            'is_active' => (bool) $m->is_active,
            'credentials' => $creds,
        ];
    }

    /** Courier saves are Settings saves too: write a Change History row (Hunt W W3). */
    private function logCourierChange(Request $request, CourierMethod $m, ?array $old): void
    {
        $new = $this->courierSnapshot($m);
        if ($old !== null && json_encode($old) === json_encode($new)) {
            return;
        }
        \Illuminate\Support\Facades\DB::table('settings_changes')->insert([
            'key' => 'courier.' . $m->id,
            'business_id' => $m->business_id,
            'old_value' => $old === null ? '' : (string) json_encode($old),
            'new_value' => (string) json_encode($new),
            'changed_by' => $request->user()?->name,
            'created_at' => now(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'courier_type' => 'required|in:' . implode(',', CourierMethod::TYPES),
            'charge_inside_dhaka' => 'nullable|numeric|min:0',
            'charge_outside_dhaka' => 'nullable|numeric|min:0',
            'default_shipping_note' => 'nullable|string|max:500',
            'credentials' => 'nullable|array',
            'sandbox' => 'nullable|boolean',
        ]);
        $creds = collect($data['credentials'] ?? [])->filter(fn ($v) => filled($v))->all();
        if (! empty($data['sandbox']) && in_array($data['courier_type'], self::SANDBOX_TYPES, true)) {
            $creds['sandbox'] = true;
        }
        // A freshly saved Pathao/Carrybee webhook secret opens the one-time
        // integration echo window (the seller pastes the webhook URL into
        // the courier panel right after saving here).
        if (in_array($data['courier_type'], ['PATHAO', 'CARRYBEE'], true) && filled($creds['webhook_secret'] ?? null)) {
            $creds['webhook_integration_pending_at'] = now()->toIso8601String();
        }
        // One live connection per API courier (the design blocks the
        // duplicate choice; the server must too, or a hand-sent form
        // creates two Pathao rows and every list picks one at random).
        if ($data['courier_type'] !== 'OTHERS'
            && CourierMethod::where('business_id', $this->businessId($request))->where('courier_type', $data['courier_type'])->where('is_active', true)->exists()) {
            return back()->with('error', __(':name is already connected - configure the existing connection instead', ['name' => CourierMethod::LABELS[$data['courier_type']] ?? $data['courier_type']]));
        }
        $method = CourierMethod::create([
            'business_id' => $this->businessId($request),
            'name' => $data['name'],
            'courier_type' => $data['courier_type'],
            'charge_inside_dhaka' => $data['charge_inside_dhaka'] ?? 0,
            'charge_outside_dhaka' => $data['charge_outside_dhaka'] ?? 0,
            'default_shipping_note' => $data['default_shipping_note'] ?? null,
            'credentials' => $creds,
            'is_active' => true,
        ]);
        $method->update(['webhook_url' => url('/api/webhooks/' . strtolower($method->courier_type) . '/dm/' . $method->id)]);
        $this->logCourierChange($request, $method, null);
        // Saving an API courier proves the credentials against the
        // courier itself first (owner order 2026-12-11): connect হলে
        // row দেখাবে, না হলে কিছুই দেখাবে না - a failed check saves
        // NO row at all, only the reason flashed back. Manual couriers
        // have no API to check against and are exempt.
        $failure = $this->credentialCheckFailure($method);
        if ($failure !== null) {
            $method->delete();
            $this->syncMethodList($request);

            return back()->with('error', $failure);
        }
        $this->autoSyncStores($method);
        $this->syncMethodList($request);

        return back()->with('success', $method->bookingMode() === 'api'
            ? __(':name connected', ['name' => $method->label()])
            : __('Courier saved'));
    }

    /** The driver's own verdict on a courier's saved credentials: the
     *  failure message to show the seller, or null when the courier
     *  checks out (or is manual, where no check exists). */
    private function credentialCheckFailure(CourierMethod $method): ?string
    {
        if ($method->bookingMode() !== 'api') {
            return null;
        }
        $result = DriverFactory::for($method)->testConnection($method);

        return $result['ok'] ? null : ($result['message'] ?? __('Could not connect - check the credentials.'));
    }

    /** After a proven connection, pull the courier's pickup stores and
     *  remember the first as the booking store, so the seller never has
     *  to type a Store ID (owner order 2026-12-11). No-op for couriers
     *  without a store list. */
    private function autoSyncStores(CourierMethod $method): void
    {
        if (! in_array($method->courier_type, ['PATHAO', 'CARRYBEE'], true)) {
            return;
        }
        $stores = DriverFactory::for($method)->syncStores($method);
        foreach ($stores as $s) {
            CourierPickupStore::updateOrCreate(
                ['courier_method_id' => $method->id, 'store_id' => $s['store_id']],
                ['name' => $s['name']]
            );
        }
        $creds = $method->credentials ?? [];
        if ($stores && empty($creds['store_id'])) {
            $creds['store_id'] = $stores[0]['store_id'];
            $method->update(['credentials' => $creds]);
        }
    }

    public function update(Request $request, CourierMethod $courier)
    {
        abort_unless($courier->business_id === $this->businessId($request), 404);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'charge_inside_dhaka' => 'nullable|numeric|min:0',
            'charge_outside_dhaka' => 'nullable|numeric|min:0',
            'default_shipping_note' => 'nullable|string|max:500',
            'credentials' => 'nullable|array',
            'sandbox' => 'nullable|boolean',
        ]);
        // Blank credential fields keep the saved secret; a filled field replaces it.
        $creds = $courier->credentials ?? [];
        $secretRotated = false;
        foreach (($data['credentials'] ?? []) as $k => $v) {
            if (filled($v)) {
                if ($k === 'webhook_secret' && ($creds['webhook_secret'] ?? null) !== $v) {
                    $secretRotated = true;
                }
                $creds[$k] = $v;
            }
        }
        // Rotating the Pathao/Carrybee webhook secret re-opens the one-time
        // integration echo window, exactly like a first save.
        if ($secretRotated && in_array($courier->courier_type, ['PATHAO', 'CARRYBEE'], true)) {
            $creds['webhook_integration_pending_at'] = now()->toIso8601String();
        }
        // Sandbox is a plain on/off flag, not a secret: on = store true, off = remove the key.
        if (array_key_exists('sandbox', $data)) {
            if (! empty($data['sandbox']) && in_array($courier->courier_type, self::SANDBOX_TYPES, true)) {
                $creds['sandbox'] = true;
            } else {
                unset($creds['sandbox']);
            }
        }
        $oldSnapshot = $this->courierSnapshot($courier);
        $before = clone $courier;
        $courier->update([
            'name' => $data['name'],
            'charge_inside_dhaka' => $data['charge_inside_dhaka'] ?? 0,
            'charge_outside_dhaka' => $data['charge_outside_dhaka'] ?? 0,
            'default_shipping_note' => $data['default_shipping_note'] ?? null,
            'credentials' => $creds,
        ]);
        // A renamed courier's old names leave the order forms' list;
        // syncMethodList below adds the new ones.
        if ($before->label() !== $courier->label()) {
            app(\App\Services\DeliveryMethodList::class)->removeForMethod($courier->business_id, $before);
        }
        $this->logCourierChange($request, $courier, $oldSnapshot);
        // The same save-time proof as a fresh connection: credentials
        // the courier rejects switch the connection off instead of
        // leaving it falsely Connected.
        $failure = $this->credentialCheckFailure($courier);
        if ($failure !== null) {
            // A failed edit never breaks a working connection: the old
            // credentials and on/off state stay exactly as they were.
            $courier->update(['credentials' => $before->credentials, 'is_active' => $before->is_active]);
            $this->syncMethodList($request);

            return back()->with('error', $failure);
        }
        // A save that carried fresh credentials and passes the check
        // turns the connection back on (an earlier failed check may
        // have left it off); a charges-only edit never reactivates a
        // courier the seller deliberately switched off.
        if (! $courier->is_active && collect($data['credentials'] ?? [])->contains(fn ($v) => filled($v))) {
            $courier->update(['is_active' => true]);
        }
        $this->autoSyncStores($courier);
        $this->syncMethodList($request);

        return back()->with('success', $courier->bookingMode() === 'api'
            ? __(':name connected', ['name' => $courier->label()])
            : __('Courier saved'));
    }

    public function toggle(Request $request, CourierMethod $courier)
    {
        abort_unless($courier->business_id === $this->businessId($request), 404);
        // Turning ON must prove the connection first (owner order
        // 2026-12-11): Connected only when the courier itself accepts
        // the credentials - a failed check stays off with the reason.
        if (! $courier->is_active) {
            $failure = $this->credentialCheckFailure($courier);
            if ($failure !== null) {
                return back()->with('error', $failure);
            }
        }
        if ($courier->is_active) {
            // Switching off removes the courier from the order forms'
            // list too; switching back on re-adds it via the sync.
            app(\App\Services\DeliveryMethodList::class)->removeForMethod($courier->business_id, $courier);
        }
        $courier->update(['is_active' => ! $courier->is_active]);
        $this->syncMethodList($request);

        return back()->with('success', $courier->is_active ? __('Courier turned on') : __('Courier turned off'));
    }

    public function setDefault(Request $request, CourierMethod $courier)
    {
        abort_unless($courier->business_id === $this->businessId($request), 404);
        // These buttons also switch the courier on, so they need the
        // same connection proof as the toggle - never a falsely
        // Connected courier whose credentials the courier rejects.
        if (! $courier->is_active && ($failure = $this->credentialCheckFailure($courier)) !== null) {
            return back()->with('error', $failure);
        }
        CourierMethod::where('business_id', $courier->business_id)->update(['is_default' => false]);
        // Default and Fallback are mutually exclusive roles: taking the
        // Default role hands the Fallback role back.
        $courier->update(['is_default' => true, 'is_preferred' => false, 'is_active' => true]);

        return back()->with('success', __('Default courier set'));
    }

    public function setPreferred(Request $request, CourierMethod $courier)
    {
        abort_unless($courier->business_id === $this->businessId($request), 404);
        if (! $courier->is_active && ($failure = $this->credentialCheckFailure($courier)) !== null) {
            return back()->with('error', $failure);
        }
        CourierMethod::where('business_id', $courier->business_id)->update(['is_preferred' => false]);
        // Default and Fallback are mutually exclusive roles: taking the
        // Fallback role hands the Default role back.
        $courier->update(['is_preferred' => true, 'is_default' => false, 'is_active' => true]);

        return back()->with('success', __('Fallback courier set'));
    }

    public function destroy(Request $request, CourierMethod $courier)
    {
        abort_unless($courier->business_id === $this->businessId($request), 404);
        // S-F6: the guard counts every parcel that is not in a terminal
        // state - not only Shipped. A booked-but-not-shipped parcel
        // (Processing with a booking) used to slip through: the delete
        // nulled the order's courier_method_id and the parcel vanished
        // from the Parcels page while physically with the courier.
        $inFlight = Order::where('business_id', $courier->business_id)
            ->where('courier_method_id', $courier->id)
            ->whereNotIn('status', ['Delivered', 'Returned', 'Cancelled', 'Lost'])
            ->exists();
        if ($inFlight) {
            return back()->with('error', __('This courier still has booked or in-transit parcels - it cannot be removed until they are delivered, returned or cancelled'));
        }
        // The deleted courier's names leave the order forms' dropdown
        // with it (the sync alone only ever adds names).
        app(\App\Services\DeliveryMethodList::class)->removeForMethod($courier->business_id, $courier);
        $courier->delete();
        $this->syncMethodList($request);

        return back()->with('success', __('Courier removed'));
    }

    public function testConnection(Request $request, CourierMethod $courier)
    {
        abort_unless($courier->business_id === $this->businessId($request), 404);
        $result = DriverFactory::for($courier)->testConnection($courier);

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function syncStores(Request $request, CourierMethod $courier)
    {
        abort_unless($courier->business_id === $this->businessId($request), 404);
        $stores = DriverFactory::for($courier)->syncStores($courier);
        foreach ($stores as $s) {
            CourierPickupStore::updateOrCreate(
                ['courier_method_id' => $courier->id, 'store_id' => $s['store_id']],
                ['name' => $s['name']]
            );
        }

        return back()->with('success', count($stores) ? __(':count pickup stores synced', ['count' => count($stores)]) : __('No stores returned by the courier'));
    }

    public function storeRule(Request $request)
    {
        $data = $request->validate([
            'scope' => 'required|in:product,category,district,area',
            'product_id' => 'nullable|integer',
            'category' => 'nullable|string|max:120',
            'district' => 'nullable|string|max:120',
            'area' => 'nullable|string|max:120',
            'courier_method_id' => 'required|integer',
            'priority' => 'nullable|integer|min:1|max:99',
        ]);
        $method = CourierMethod::where('business_id', $this->businessId($request))->findOrFail($data['courier_method_id']);
        // A rule with nothing to match on can never fire - refuse it
        // instead of saving a dead row behind a success message. A
        // product rule may only name this shop's own product.
        $scopeValue = $data['scope'] === 'product' ? ($data['product_id'] ?? null) : trim((string) ($data[$data['scope']] ?? ''));
        if (! $scopeValue) {
            return back()->with('error', __('Choose what this rule matches first'));
        }
        if ($data['scope'] === 'product'
            && ! \App\Models\Product::where('business_id', $this->businessId($request))->whereKey($data['product_id'])->exists()) {
            abort(404);
        }
        CourierAssignmentRule::create([
            'business_id' => $this->businessId($request),
            'scope' => $data['scope'],
            'product_id' => $data['scope'] === 'product' ? ($data['product_id'] ?? null) : null,
            'category' => $data['scope'] === 'category' ? ($data['category'] ?? null) : null,
            'district' => $data['scope'] === 'district' ? ($data['district'] ?? null) : null,
            'area' => $data['scope'] === 'area' ? ($data['area'] ?? null) : null,
            'courier_method_id' => $method->id,
            'priority' => $data['priority'] ?? 10,
            'is_active' => true,
        ]);

        return back()->with('success', __('Rule added'));
    }

    public function destroyRule(Request $request, CourierAssignmentRule $rule)
    {
        abort_unless($rule->business_id === $this->businessId($request), 404);
        $rule->delete();

        return back()->with('success', __('Rule removed'));
    }

    /** Keep the shop's own form-facing method list in step with its
     *  active connections (per-business list — see DeliveryMethodList). */
    private function syncMethodList(Request $request): void
    {
        app(\App\Services\DeliveryMethodList::class)->syncFromConnections($this->businessId($request));
    }
}
