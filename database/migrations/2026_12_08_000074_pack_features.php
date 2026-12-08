<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner order 2026-12-08: features vary by pack. A pack now carries a
 * list of included feature keys (PointPack::FEATURE_CATALOG); the first
 * gated feature is the PBX Call Center ('call_center'). Existing packs
 * are seeded by tier so the change is visible out of the box: Growth
 * and Enterprise packs include the Call Center, Startup packs do not.
 * The platform admin can flip any pack's features at any time in
 * Settings -> Seller Packages; a buyer's features are snapshotted onto
 * their wallet at purchase (TokenService::purchase), so editing a pack
 * never takes a feature away from a seller who already bought it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('point_packs', function (Blueprint $table) {
            $table->json('features')->nullable()->after('validity_type');
        });

        foreach (DB::table('point_packs')->get(['id', 'name', 'price_bdt']) as $pack) {
            $name = strtolower((string) $pack->name);
            $include = str_starts_with($name, 'growth')
                || str_starts_with($name, 'enterprise')
                || (! str_starts_with($name, 'startup') && (float) $pack->price_bdt >= 2500);
            DB::table('point_packs')->where('id', $pack->id)->update([
                'features' => json_encode($include ? ['call_center'] : []),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('point_packs', function (Blueprint $table) {
            $table->dropColumn('features');
        });
    }
};
