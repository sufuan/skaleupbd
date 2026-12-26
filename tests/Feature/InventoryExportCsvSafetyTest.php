<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\User;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryExportCsvSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_products_csv_export_includes_utf8_bom_and_sanitizes_formulas(): void
    {
        $biz = Business::create([
            'public_id' => 'SN-INVCSV',
            'name' => 'Inv CSV Shop',
            'status' => 'approved',
        ]);
        $pack = PointPack::create([
            'name' => 'Test Pack',
            'price_bdt' => 500,
            'credits' => 100,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => [],
        ]);
        app(TokenService::class)->purchase($biz->id, $pack->id, 500, 'test', null, null);
        $user = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true]);

        Product::create([
            'business_id' => $biz->id,
            'name' => '=SUM(1+1) বাংলা শার্ট',
            'sku' => 'CSV-SAFE-01',
            'type' => 'single',
            'price' => 450.50,
            'cost' => 250.25,
            'stock_qty' => 12,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $res = $this->actingAs($user)->get('/inventory/products/export?format=csv');
        $res->assertOk();
        $csv = $res->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=SUM(1+1)", $csv);
        $this->assertStringContainsString('বাংলা শার্ট', $csv);
    }
}
