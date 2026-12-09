<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// POS barcode scanning (owner order 2026-12-09): a product can carry
// the barcode printed on its packet (EAN / Code128 / any code the
// shop's scanner reads). The POS scan box matches this code first,
// then falls back to the SKU, so products without a printed barcode
// can still be scanned by their SKU label.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('barcode', 120)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['barcode']);
            $table->dropColumn('barcode');
        });
    }
};
