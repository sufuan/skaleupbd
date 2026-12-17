<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money audit 2 + 4:
 *  - (method, trx_id) becomes UNIQUE on seller_payment_claims, so the
 *    same offline payment can never be submitted twice even when two
 *    submissions race past the application check. Legacy rows are
 *    normalised first (canonical method spelling, TrxID stripped to
 *    upper-case alphanumerics — the same normalisation submitPayment
 *    applies); where duplicates already exist the earliest claim
 *    keeps the TrxID and later ones have it cleared with the original
 *    preserved in admin_note, so the index can be created without
 *    deleting history.
 *  - pack_features freezes a pack's feature list on the claim at
 *    creation, completing the claim snapshot approval credits from.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seller_payment_claims')) {
            return;
        }

        if (! Schema::hasColumn('seller_payment_claims', 'pack_features')) {
            Schema::table('seller_payment_claims', function (Blueprint $table) {
                $table->json('pack_features')->nullable()->after('pack_credits');
            });
        }

        // Normalise legacy method/TrxID spellings.
        foreach (DB::table('seller_payment_claims')->whereNotNull('trx_id')->get(['id', 'method', 'trx_id']) as $row) {
            $method = ['bkash' => 'bKash', 'nagad' => 'Nagad'][strtolower(trim((string) $row->method))] ?? $row->method;
            $trx = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $row->trx_id));
            $trx = $trx === '' ? null : $trx;
            if ($method !== $row->method || $trx !== $row->trx_id) {
                DB::table('seller_payment_claims')->where('id', $row->id)
                    ->update(['method' => $method, 'trx_id' => $trx]);
            }
        }

        // Clear later duplicates (earliest claim keeps the TrxID).
        $seen = [];
        $rows = DB::table('seller_payment_claims')
            ->whereNotNull('method')->whereNotNull('trx_id')
            ->orderBy('id')->get(['id', 'method', 'trx_id', 'admin_note']);
        foreach ($rows as $row) {
            $key = $row->method.'|'.$row->trx_id;
            if (! isset($seen[$key])) {
                $seen[$key] = $row->id;
                continue;
            }
            $note = trim((string) $row->admin_note);
            $marker = '[duplicate TrxID '.$row->trx_id.' via '.$row->method
                .' cleared by migration; kept on claim #'.$seen[$key].']';
            DB::table('seller_payment_claims')->where('id', $row->id)->update([
                'trx_id' => null,
                'admin_note' => $note === '' ? $marker : $note.' '.$marker,
            ]);
        }

        $hasIndex = collect(Schema::getIndexes('seller_payment_claims'))
            ->contains(fn ($i) => ($i['name'] ?? null) === 'seller_claims_method_trx_unique');
        if (! $hasIndex) {
            Schema::table('seller_payment_claims', function (Blueprint $table) {
                $table->unique(['method', 'trx_id'], 'seller_claims_method_trx_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('seller_payment_claims')) {
            return;
        }
        $hasIndex = collect(Schema::getIndexes('seller_payment_claims'))
            ->contains(fn ($i) => ($i['name'] ?? null) === 'seller_claims_method_trx_unique');
        if ($hasIndex) {
            Schema::table('seller_payment_claims', function (Blueprint $table) {
                $table->dropUnique('seller_claims_method_trx_unique');
            });
        }
        if (Schema::hasColumn('seller_payment_claims', 'pack_features')) {
            Schema::table('seller_payment_claims', function (Blueprint $table) {
                $table->dropColumn('pack_features');
            });
        }
    }
};
