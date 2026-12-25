<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\Role;
use App\Models\Storefront;
use App\Models\User;
use App\Services\FinanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceStep3UiPropsTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $owner;

    private User $entryStaff;

    private FinanceAccount $cash;

    private FinanceAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->biz = Business::create(['name' => 'UI Shop', 'public_id' => 'ui-shop-'.uniqid(), 'status' => 'approved']);
        Storefront::create(['business_id' => $this->biz->id, 'subdomain' => 'ui-shop-'.uniqid(), 'status' => 'published']);
        $this->owner = User::factory()->create([
            'business_id' => $this->biz->id, 'is_owner' => true, 'role' => 'admin',
            'finance_access' => 'full', 'email_verified_at' => now(),
        ]);
        $role = Role::create([
            'business_id' => $this->biz->id,
            'name' => 'Entry Clerk',
            'permissions' => ['finance' => ['view' => true, 'edit' => true, 'delete' => false, 'export' => false]],
        ]);
        $this->entryStaff = User::factory()->create([
            'business_id' => $this->biz->id, 'is_owner' => false, 'role' => 'staff',
            'role_id' => $role->id, 'staff_active' => true, 'finance_access' => 'entry',
            'email_verified_at' => now(),
        ]);

        app(FinanceService::class)->ensureCategories($this->biz->id);
        $this->cash = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Shop Cash', 'type' => 'cash', 'opening_balance' => 1000, 'active' => true]);
        $this->bank = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'City Bank', 'type' => 'bank', 'opening_balance' => 5000, 'active' => true, 'bank_name' => 'City Bank PLC', 'account_number' => '123456']);
    }

    public function test_entry_only_staff_never_receives_balances_or_totals_in_props(): void
    {
        foreach (['/finance', '/finance/accounts', '/finance/income-expense', '/finance/cash-flow'] as $url) {
            $props = $this->actingAs($this->entryStaff)->get($url)->assertOk()->viewData('page')['props'];
            $this->assertFalse($props['canSee'], "canSee must be false on {$url}");
            foreach ($props['accounts'] as $a) {
                $this->assertNull($a['balance'], "account balance leaked on {$url}");
                $this->assertNull($a['opening'], "opening balance leaked on {$url}");
            }
            $this->assertArrayNotHasKey('figures', $props);
            $this->assertNull($props['reconciliation'] ?? null);
            $this->assertNull($props['operatingExpenseTotal'] ?? null);
            $this->assertNull($props['supplierPaidTotal'] ?? null);
        }
    }

    public function test_precision_toggle_persists_per_user_and_renders_on_all_pages(): void
    {
        $this->actingAs($this->owner)->postJson('/finance/preferences/precision', ['mode' => 'exact'])
            ->assertOk()->assertJson(['ok' => true, 'mode' => 'exact']);

        foreach (['/finance', '/finance/accounts', '/finance/income-expense', '/finance/cash-flow'] as $url) {
            $props = $this->actingAs($this->owner)->get($url)->assertOk()->viewData('page')['props'];
            $this->assertSame('exact', $props['moneyPrecision'], "precision mode missing on {$url}");
        }

        // Entry staff still has independent default 'whole'
        $staffProps = $this->actingAs($this->entryStaff)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertSame('whole', $staffProps['moneyPrecision']);
    }

    public function test_cashflow_excludes_internal_transfers_and_reconciles_opening_in_out_closing(): void
    {
        $fin = app(FinanceService::class);
        $cat = FinanceCategory::where('business_id', $this->biz->id)->where('kind', 'expense')->firstOrFail();

        // External expense 400 + internal transfer 600 (Cash -> Bank)
        $fin->post($this->biz->id, [
            'account_id' => $this->cash->id, 'direction' => 'out', 'type' => 'expense',
            'amount' => 400, 'category_id' => $cat->id, 'note' => 'Packaging',
        ], $this->owner);
        $fin->transfer($this->biz->id, $this->cash->id, $this->bank->id, 600, 'Bank deposit', $this->owner);

        $props = $this->actingAs($this->owner)->get('/finance/cash-flow')->assertOk()->viewData('page')['props'];
        $todayDay = $props['days'][0];
        $this->assertEquals(0.0, (float) $todayDay['in'], 'Internal transfer must NOT inflate Cash In');
        $this->assertEquals(400.0, (float) $todayDay['out'], 'Internal transfer must NOT inflate Cash Out');
        $this->assertEquals(600.0, (float) $props['internalTransfers7d'], 'Internal transfer shown separately');

        // Per-account reconciliation: Cash opening 1000 + in 0 - out 1000 = 0
        $cashProps = $this->actingAs($this->owner)->get('/finance/cash-flow?account='.$this->cash->id)->assertOk()->viewData('page')['props'];
        $rec = $cashProps['reconciliation'];
        $this->assertEquals(1000.0, (float) $rec['opening']);
        $this->assertEquals(0.0, (float) $rec['in']);
        $this->assertEquals(1000.0, (float) $rec['out']);
        $this->assertEquals(0.0, (float) $rec['closing']);
    }

    public function test_wizard_persists_until_all_three_types_or_dismissed_and_ie_separates_supplier_payments(): void
    {
        // Only cash & bank exist (mobile missing) -> wizardComplete is false
        $dash = $this->actingAs($this->owner)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertTrue($dash['setupDone']);
        $this->assertFalse($dash['wizardComplete']);
        $this->assertSame(7, $dash['stalePayoutDays']);

        // Dismiss wizard explicitly -> wizardComplete becomes true
        $this->actingAs($this->owner)->post('/finance/wizard/dismiss')->assertRedirect()->assertSessionHas('success');
        $dash2 = $this->actingAs($this->owner)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertTrue($dash2['wizardComplete']);

        // Income & Expense separates Operating Expense (300) vs Supplier Payment (1200)
        $fin = app(FinanceService::class);
        $cat = FinanceCategory::where('business_id', $this->biz->id)->where('kind', 'expense')->firstOrFail();
        $fin->post($this->biz->id, ['account_id' => $this->cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 300, 'category_id' => $cat->id, 'source' => 'manual'], $this->owner);
        $fin->post($this->biz->id, ['account_id' => $this->bank->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 1200, 'category_id' => $cat->id, 'source' => 'purchase'], $this->owner);

        $ie = $this->actingAs($this->owner)->get('/finance/income-expense')->assertOk()->viewData('page')['props'];
        $this->assertEquals(300.0, (float) $ie['operatingExpenseTotal']);
        $this->assertEquals(1200.0, (float) $ie['supplierPaidTotal']);
    }
}
