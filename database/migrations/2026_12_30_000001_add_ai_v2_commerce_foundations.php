<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'sale_type')) {
                    $table->string('sale_type', 20)->default('single');
                }
                if (! Schema::hasColumn('products', 'unit_label')) {
                    $table->string('unit_label', 30)->default('পিস');
                }
                if (! Schema::hasColumn('products', 'units_per_pack')) {
                    $table->decimal('units_per_pack', 10, 3)->default(1);
                }
                if (! Schema::hasColumn('products', 'min_order_qty')) {
                    $table->decimal('min_order_qty', 10, 3)->default(1);
                }
                if (! Schema::hasColumn('products', 'qty_step')) {
                    $table->decimal('qty_step', 10, 3)->default(1);
                }
                if (! Schema::hasColumn('products', 'stock_unit_mode')) {
                    $table->string('stock_unit_mode', 16)->default('pack');
                }
                if (! Schema::hasColumn('products', 'allow_mix_variants')) {
                    $table->boolean('allow_mix_variants')->default(false);
                }
                if (! Schema::hasColumn('products', 'volume_discounts')) {
                    $table->json('volume_discounts')->nullable();
                }
                if (! Schema::hasColumn('products', 'ai_pack_meta')) {
                    $table->json('ai_pack_meta')->nullable();
                }
            });
        }

        if (! Schema::hasTable('product_image_embeddings')) {
            Schema::create('product_image_embeddings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->index();
                $table->unsignedBigInteger('product_id')->index();
                $table->string('image_path', 255);
                $table->string('category_label', 80)->nullable();
                $table->text('visual_summary')->nullable();
                $table->longText('embedding_json')->nullable();
                $table->string('dhash', 32)->nullable()->index();
                $table->string('model', 80)->nullable();
                $table->timestamps();

                $table->unique(['business_id', 'product_id', 'image_path'], 'prod_img_emb_unique');
            });
        }

        if (! Schema::hasTable('order_edit_histories')) {
            Schema::create('order_edit_histories', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('business_id')->index();
                $table->string('action', 24); // create | update | cancel
                $table->string('source', 24)->default('seller'); // ai | seller | admin | system
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('actor_name', 120)->nullable();
                $table->json('before_json')->nullable();
                $table->json('after_json')->nullable();
                $table->string('reason', 255)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('seller_settings') && ! Schema::hasColumn('seller_settings', 'ai_v2_commerce_enabled')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $table->boolean('ai_v2_commerce_enabled')->default(false);
            });
        }

        if (Schema::hasTable('conversations') && ! Schema::hasColumn('conversations', 'commerce_state')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->string('commerce_state', 32)->default('BROWSING')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('conversations') && Schema::hasColumn('conversations', 'commerce_state')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->dropIndex(['commerce_state']);
                $table->dropColumn('commerce_state');
            });
        }

        if (Schema::hasTable('seller_settings') && Schema::hasColumn('seller_settings', 'ai_v2_commerce_enabled')) {
            Schema::table('seller_settings', function (Blueprint $table) {
                $table->dropColumn('ai_v2_commerce_enabled');
            });
        }

        Schema::dropIfExists('order_edit_histories');
        Schema::dropIfExists('product_image_embeddings');

        if (Schema::hasTable('products')) {
            $cols = array_values(array_filter([
                'sale_type', 'unit_label', 'units_per_pack', 'min_order_qty',
                'qty_step', 'stock_unit_mode', 'allow_mix_variants',
                'volume_discounts', 'ai_pack_meta',
            ], fn ($c) => Schema::hasColumn('products', $c)));

            if ($cols !== []) {
                Schema::table('products', function (Blueprint $table) use ($cols) {
                    $table->dropColumn($cols);
                });
            }
        }
    }
};
