<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'loyalty_points')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->integer('loyalty_points')->default(0)->after('lifetime_value');
            });
        }

        if (! Schema::hasTable('customer_loyalty_ledgers')) {
            Schema::create('customer_loyalty_ledgers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->string('type', 20); // earn | redeem | adjust | reverse
                $table->integer('points'); // signed (+earn/+adjust, -redeem/-reverse)
                $table->integer('balance_after')->default(0);
                $table->string('idempotency_key', 120)->nullable()->unique();
                $table->string('note', 255)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['business_id', 'customer_id', 'created_at'], 'cll_biz_cust_created_idx');
                $table->index(['business_id', 'order_id'], 'cll_biz_order_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_loyalty_ledgers');
        if (Schema::hasColumn('customers', 'loyalty_points')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('loyalty_points');
            });
        }
    }
};
