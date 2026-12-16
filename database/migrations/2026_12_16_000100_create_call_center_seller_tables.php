<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Call Center (seller side) data model.
 *
 * Lives NEXT TO the production telephony engine and never alters its tables
 * (call_logs, call_balance_holds, pbx_*): the engine keeps writing its own rows,
 * this module reads them (see CallEvidence / CallAttempt) and owns the rest.
 *
 * Money note: the minute balance is NOT duplicated here - the engine already
 * debits autocall.{biz}.balance (taka, 1 taka = 1 minute at the platform rate)
 * on every settled call, so call_accounts reads/writes that one balance.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Admin-configurable call packages (separate from website packages).
        Schema::create('call_packages', function (Blueprint $t) {
            $t->id();
            $t->string('key', 30)->unique();
            $t->string('name', 80);
            $t->decimal('price_monthly', 12, 2)->nullable();
            $t->unsignedSmallInteger('staff_limit')->nullable();
            $t->json('features')->nullable();
            $t->boolean('is_contact_only')->default(false);
            $t->boolean('is_popular')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('call_minute_packs', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->decimal('amount', 12, 2);
            $t->boolean('is_featured')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        // Own-number inventory. `number` unique + one business_id per row = a number
        // can never belong to two sellers.
        Schema::create('call_numbers', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();
            $t->string('status', 12)->default('available')->index(); // available | requested | assigned
            $t->decimal('fee', 12, 2)->default(0);
            $t->string('sip_extension', 40)->nullable();
            $t->unsignedBigInteger('business_id')->nullable()->index();
            $t->timestamp('requested_at')->nullable();
            $t->timestamp('assigned_at')->nullable();
            $t->timestamps();
        });

        // One per seller.
        Schema::create('call_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id')->unique();
            $t->unsignedBigInteger('call_package_id')->nullable();
            $t->string('number_mode', 10)->nullable(); // shared | own
            $t->unsignedBigInteger('call_number_id')->nullable();
            $t->boolean('ever_had_minutes')->default(false);
            $t->boolean('test_call_passed')->default(false);
            $t->unsignedSmallInteger('late_minutes')->default(30);
            $t->boolean('fee_overdue')->default(false);
            $t->timestamp('package_renews_at')->nullable();
            $t->boolean('auto_call_enabled')->default(false);
            $t->string('auto_key1_action', 10)->default('confirm'); // confirm | tag | agent | none
            $t->string('auto_key2_action', 10)->default('tag');
            $t->text('auto_announcement')->nullable();
            $t->timestamps();
        });

        // Staff are picked from HRM (users). Soft delete keeps their history.
        Schema::create('call_staff', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('user_id');
            $t->string('phone', 15);
            $t->boolean('is_active')->default(true);
            $t->softDeletes();
            $t->timestamps();
            $t->index(['business_id', 'user_id']);
        });

        // Package / number / minutes / renewal payments - one table, one flow.
        Schema::create('call_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->string('kind', 10); // package | number | minutes | renewal
            $t->decimal('amount', 12, 2);
            $t->string('method', 10); // bKash | Nagad
            $t->string('from_number', 15);
            $t->string('trx_id', 60);
            $t->string('status', 10)->default('pending'); // pending | approved | rejected
            $t->string('reject_reason', 300)->nullable();
            $t->json('meta')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('applied_at')->nullable(); // set once: approval is idempotent
            $t->timestamps();
            $t->unique(['method', 'trx_id']);
            $t->index(['business_id', 'status']);
            $t->index(['business_id', 'kind', 'status']);
        });

        Schema::create('call_package_leads', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->string('phone', 15);
            $t->string('status', 10)->default('new');
            $t->timestamps();
        });

        // Which staff/owner holds an order, how many tries, escalation.
        Schema::create('order_call_state', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('order_id')->unique();
            $t->unsignedBigInteger('claimed_by_user_id')->nullable()->index();
            $t->unsignedTinyInteger('tries')->default(0);
            $t->string('state', 10)->default('wait'); // wait | retry | owner | done
            $t->timestamp('first_call_at')->nullable();
            $t->unsignedInteger('first_call_delay_minutes')->nullable();
            $t->timestamp('escalated_to_owner_at')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->unsignedBigInteger('confirmed_evidence_id')->nullable();
            $t->timestamps();
            $t->index(['business_id', 'state']);
        });

        // Our own record of "who really placed the call" (the engine row only knows
        // the shop's seat holder). Written when a call starts.
        Schema::create('call_attempts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('call_log_id')->unique(); // engine row
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('order_id')->nullable();
            $t->unsignedBigInteger('missed_callback_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        // Append-only proof of every finished call. Never updated, never deleted.
        Schema::create('call_evidence', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('call_log_id')->unique(); // engine row it was taken from
            $t->unsignedBigInteger('user_id')->nullable();   // who made / answered it
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('direction', 3);   // in | out
            $t->string('customer_name', 120)->nullable();
            $t->string('customer_phone', 30)->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->unsignedInteger('duration_seconds')->default(0);
            $t->string('status', 10); // answered | missed | no_answer
            $t->unsignedInteger('minutes_charged')->default(0);
            $t->string('recording_url', 255)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['business_id', 'started_at']);
            $t->index(['business_id', 'user_id']);
        });

        Schema::create('missed_callbacks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->string('customer_phone', 30);
            $t->string('name', 120)->nullable();
            $t->unsignedSmallInteger('tries')->default(1);
            $t->timestamp('last_missed_at')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('result', 12)->nullable(); // done | not_interested | later | wrong_number
            $t->timestamps();
            $t->index(['business_id', 'result']);
        });

        Schema::create('call_reviews', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('call_evidence_id');
            $t->json('tags')->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('reviewed_by');
            $t->timestamp('created_at')->nullable();
            $t->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['call_reviews', 'missed_callbacks', 'call_evidence', 'call_attempts', 'order_call_state',
            'call_package_leads', 'call_payments', 'call_staff', 'call_accounts', 'call_numbers',
            'call_minute_packs', 'call_packages'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
