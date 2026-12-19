<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS split payment, partial due and counter return/exchange
 * (owner order 2026-12-19).
 *
 * The order row stays the one money truth: grand_total is what the
 * sale is worth now, advance is what has actually been collected
 * (Finance already posts advance, exactly once). These tables are
 * the detail behind those two figures - which methods the money
 * came by, what was handed back, what was refunded - never a second
 * ledger that can disagree with the order.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_returns')) {
            Schema::create('pos_returns', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('business_id')->index();
                $t->unsignedBigInteger('order_id')->index();
                $t->string('type', 20); // return | exchange
                $t->unsignedBigInteger('exchange_order_id')->nullable()->index();
                // Value of the goods handed back, discount share included.
                $t->decimal('returned_value', 12, 2)->default(0);
                // Cash/method money actually given back (a return first
                // clears any due; only the excess is refunded).
                $t->decimal('refund_amount', 12, 2)->default(0);
                // Refundable value carried into the exchange sale instead.
                $t->decimal('credit_amount', 12, 2)->default(0);
                $t->string('reason', 255)->nullable();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pos_return_items')) {
            Schema::create('pos_return_items', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('pos_return_id')->index();
                $t->unsignedBigInteger('order_item_id')->nullable()->index();
                $t->unsignedBigInteger('product_id')->nullable();
                $t->unsignedBigInteger('variant_id')->nullable();
                $t->string('name');
                $t->string('variant_name')->nullable();
                $t->unsignedInteger('qty');
                $t->decimal('unit_price', 12, 2)->default(0);
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pos_payments')) {
            Schema::create('pos_payments', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('business_id')->index();
                $t->unsignedBigInteger('order_id')->index();
                $t->unsignedBigInteger('pos_return_id')->nullable()->index();
                $t->string('kind', 20); // payment | refund
                $t->string('method', 40);
                $t->decimal('amount', 12, 2);
                $t->string('reference', 120)->nullable(); // bKash/Nagad TrxID etc.
                $t->string('note', 255)->nullable();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_payments');
        Schema::dropIfExists('pos_return_items');
        Schema::dropIfExists('pos_returns');
    }
};
