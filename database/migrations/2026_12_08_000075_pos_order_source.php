<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * POS (owner order 2026-12-08): every existing shop gains the POS
 * order source, so counter sales sit in the same order list and the
 * same reports as online orders, told apart only by their source.
 * New shops get the same row from BusinessProvisioner.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (DB::table('businesses')->pluck('id') as $bizId) {
            $exists = DB::table('order_sources')
                ->where('business_id', $bizId)->where('code', 'POS')->exists();
            if (! $exists) {
                $sort = (int) (DB::table('order_sources')->where('business_id', $bizId)->max('sort') ?? 0) + 1;
                DB::table('order_sources')->insert([
                    'business_id' => $bizId, 'code' => 'POS', 'label' => 'POS (Counter Sale)',
                    'is_visible' => true, 'sort' => $sort,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('order_sources')->where('code', 'POS')->delete();
    }
};
