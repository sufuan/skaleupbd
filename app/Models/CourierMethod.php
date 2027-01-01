<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourierMethod extends Model
{
    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'credentials' => 'encrypted:array',
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'is_preferred' => 'boolean',
        'shared_fraud_checker_enabled' => 'boolean',
        'charge_inside_dhaka' => 'decimal:2',
        'charge_outside_dhaka' => 'decimal:2',
    ];

    public const TYPES = ['PATHAO', 'STEADFAST', 'REDX', 'CARRYBEE', 'PAPERFLY', 'OTHERS'];

    public const LABELS = [
        'PATHAO' => 'Pathao', 'STEADFAST' => 'Steadfast', 'REDX' => 'RedX', 'CARRYBEE' => 'Carrybee',
        'PAPERFLY' => 'Paperfly', 'ECOURIER' => 'eCourier', 'BAHOK' => 'Bahok', 'OTHERS' => 'Manual (Other)',
    ];

    /** Courier class per plan 10.7c: A full API, B booking API, C manual. */
    public function courierClass(): string
    {
        return match ($this->courier_type) {
            'STEADFAST' => 'A',
            'PATHAO', 'REDX', 'CARRYBEE', 'ECOURIER', 'PAPERFLY', 'BAHOK' => 'B',
            default => 'C',
        };
    }

    /** Paperfly's booking API is unverified (brief §7) — it books by recorded CN, like a manual courier. */
    public function bookingMode(): string
    {
        return in_array($this->courier_type, ['OTHERS'], true) ? 'manual' : 'api';
    }

    /**
     * The credential key that authenticates this courier's webhook
     * events, or null when the courier has no verifiable webhook
     * (Bahok / manual couriers have no webhook route at all).
     */
    public function webhookCredentialKey(): ?string
    {
        return match ($this->courier_type) {
            'STEADFAST', 'REDX' => 'webhook_token',
            'PATHAO', 'CARRYBEE', 'PAPERFLY', 'ECOURIER' => 'webhook_secret',
            default => null,
        };
    }

    public function hasWebhookCredential(): bool
    {
        $key = $this->webhookCredentialKey();

        return $key !== null && filled(($this->credentials ?? [])[$key] ?? null);
    }

    /**
     * Pathao / Carrybee onboarding hands the webhook secret back to the
     * courier once, in the integration event's response header, so the
     * courier can store it. That echo is only allowed in a short window
     * after the seller saves or rotates the secret in Settings (the
     * moment they are pasting the webhook URL into the courier panel):
     * saving stamps credentials.webhook_integration_pending_at, the
     * first successful echo clears it, and after 24 hours it is stale
     * either way. Outside the window the integration event is answered
     * plainly and the secret never leaves the server.
     */
    public function webhookIntegrationPending(): bool
    {
        $at = ($this->credentials ?? [])['webhook_integration_pending_at'] ?? null;
        if (! is_string($at) || $at === '') {
            return false;
        }
        try {
            $when = \Carbon\Carbon::parse($at);
        } catch (\Throwable) {
            return false;
        }

        return $when->between(now()->subHours(24), now()->addMinutes(5));
    }

    public function clearWebhookIntegrationPending(): void
    {
        $creds = $this->credentials ?? [];
        if (! array_key_exists('webhook_integration_pending_at', $creds)) {
            return;
        }
        unset($creds['webhook_integration_pending_at']);
        $this->credentials = $creds;
        $this->save();
    }

    public function label(): string
    {
        return $this->name ?: (self::LABELS[$this->courier_type] ?? $this->courier_type);
    }

    /**
     * Implemented API couriers this shop has NOT connected (no active
     * method row). The booking modal lists them as "Not connected"
     * cards with a Connect link - until now only connected couriers
     * appeared anywhere in the booking flow, which read as "the
     * others are not supported" (owner finding, 2026-12-02).
     *
     * @return array<int, array{type: string, label: string}>
     */
    /** Active courier methods of a shop, with pickup stores. */
    public static function activeFor(int $biz)
    {
        return self::where('business_id', $biz)->where('is_active', true)->with('pickupStores')->orderBy('name')->get();
    }

    /** The Send to Courier modal's courier list for a shop. */
    public static function optionsFor(int $biz, ?Order $order = null): array
    {
        return self::activeFor($biz)->map(function (CourierMethod $m) use ($order) {
            return [
                'id' => $m->id, 'name' => $m->name, 'label' => $m->label(), 'type' => $m->courier_type, 'courier_type' => $m->courier_type, 'is_active' => $m->is_active,
                'class' => $m->courierClass(), 'booking_mode' => $m->bookingMode(),
                'charge' => $order ? $m->chargeFor($order->effectiveDistrict()) : null,
                'charge_inside' => (float) $m->charge_inside_dhaka, 'charge_outside' => (float) $m->charge_outside_dhaka,
                'is_default' => $m->is_default, 'is_preferred' => $m->is_preferred,
                // A store id saved on the connection itself (credentials)
                // is a working pickup store - the modal must not warn
                // "no store synced" when one is saved there.
                'has_store_id' => ! empty($m->credentials['store_id']),
                'stores' => $m->pickupStores->map(fn ($s) => ['id' => $s->id, 'store_id' => $s->store_id, 'name' => $s->name, 'is_default' => $s->is_default])->all(),
            ];
        })->all();
    }

    public static function unconnectedImplemented(int $biz): array
    {
        $connected = self::where('business_id', $biz)->where('is_active', true)
            ->pluck('courier_type')->all();
        $out = [];
        foreach (self::TYPES as $type) {
            if ($type === 'BAHOK' || $type === 'OTHERS') {
                continue; // no API connection exists for these
            }
            if (! in_array($type, $connected, true)) {
                $out[] = ['type' => $type, 'label' => self::LABELS[$type]];
            }
        }

        return $out;
    }

    /** The one inside-Dhaka test every charge and zone label reads. */
    public static function isInsideDhaka(?string $district): bool
    {
        $d = strtolower(trim((string) $district));
        if ($d === '') {
            return false;
        }
        // "Outside Dhaka" is the zone label effectiveDistrict() hands
        // back for an outside-Dhaka delivery method - it CONTAINS the
        // word Dhaka, so the negation must be read before the name,
        // or every outside parcel is charged the inside rate.
        if (str_contains($d, 'outside') || str_contains($d, 'non-dhaka') || str_contains($d, 'not dhaka')) {
            return false;
        }
        if (str_contains($d, 'dhaka')) {
            return true;
        }
        // WooCommerce sends the ISO state code instead of the district
        // name (its Bangladesh state list maps BD-13 to Dhaka), and the
        // order's district column keeps that string — "BD-13" is Dhaka.
        return preg_replace('/[^a-z0-9]/', '', $d) === 'bd13';
    }

    public function chargeFor(?string $district): float
    {
        return (float) (self::isInsideDhaka($district) ? $this->charge_inside_dhaka : $this->charge_outside_dhaka);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function pickupStores(): HasMany
    {
        return $this->hasMany(CourierPickupStore::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(CourierSettlement::class);
    }
}
