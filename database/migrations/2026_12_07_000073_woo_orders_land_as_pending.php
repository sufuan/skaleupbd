<?php

// Owner order 2026-12-07: WooCommerce orders were landing as Processing
// and going straight to Delivery / Ready to Ship, skipping the seller's
// approval step. The code default (WooCommerceConnectService::
// DEFAULT_STATUS_MAP) now maps Woo "processing" to our Pending. This
// migration rewrites the STORED map on existing connections — but only
// where the stored map is exactly the old default, so a seller who
// customised their mapping in the UI keeps their own choice.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private string $oldDefault = '{"processing":"Processing","on-hold":"Pending"}';

    private string $newDefault = '{"processing":"Pending","on-hold":"Pending"}';

    public function up(): void
    {
        DB::table('integration_connections')
            ->where('platform', 'woo')
            ->where('woo_status_map', $this->oldDefault)
            ->update(['woo_status_map' => $this->newDefault]);
    }

    public function down(): void
    {
        DB::table('integration_connections')
            ->where('platform', 'woo')
            ->where('woo_status_map', $this->newDefault)
            ->update(['woo_status_map' => $this->oldDefault]);
    }
};
