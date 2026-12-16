<?php

namespace Tests\Feature;

use App\Models\CallEvidence;
use App\Models\CallNumber;
use App\Models\CallPayment;
use Database\Seeders\CallCenterSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/** Step B: the new call-center tables, their guarantees and the starter seeder. */
class CallCenterSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_tables_exist_and_engine_tables_are_untouched(): void
    {
        foreach (['call_packages', 'call_minute_packs', 'call_numbers', 'call_accounts', 'call_staff', 'call_payments',
            'call_package_leads', 'order_call_state', 'call_attempts', 'call_evidence', 'missed_callbacks', 'call_reviews'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        // The production telephony engine's own tables still carry their original columns.
        foreach (['call_logs', 'call_balance_holds', 'pbx_events', 'pbx_seats'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $this->assertFalse(Schema::hasColumn('call_logs', 'confirmed'));
    }

    public function test_seeder_is_idempotent_and_seeds_five_dev_numbers(): void
    {
        $this->seed(CallCenterSeeder::class);
        $this->seed(CallCenterSeeder::class);
        $this->assertSame(3, \App\Models\CallPackage::count());
        $this->assertSame(5, \App\Models\CallMinutePack::count());
        $this->assertSame(5, CallNumber::count());
        $this->assertSame(5, CallNumber::available()->count());
    }

    public function test_a_number_cannot_exist_twice(): void
    {
        CallNumber::create(['number' => '09600000001']);
        $this->expectException(QueryException::class);
        CallNumber::create(['number' => '09600000001']);
    }

    public function test_the_same_trx_id_cannot_be_used_twice_per_method(): void
    {
        $row = ['business_id' => 1, 'kind' => 'minutes', 'amount' => 350, 'method' => 'bKash', 'from_number' => '01712345678', 'trx_id' => 'ABC123XYZ9'];
        CallPayment::create($row);
        CallPayment::create(['method' => 'Nagad'] + $row); // another method: allowed
        $this->expectException(QueryException::class);
        CallPayment::create($row);
    }

    public function test_call_evidence_is_append_only(): void
    {
        $e = CallEvidence::create([
            'business_id' => 1, 'call_log_id' => 10, 'direction' => 'out', 'status' => 'answered', 'duration_seconds' => 75, 'minutes_charged' => 2,
        ]);
        $this->assertNotNull($e->created_at);

        try {
            $e->update(['minutes_charged' => 0]);
            $this->fail('update must be refused');
        } catch (LogicException) {
        }
        try {
            $e->delete();
            $this->fail('delete must be refused');
        } catch (LogicException) {
        }
        $this->assertSame(2, $e->fresh()->minutes_charged);
    }
}
