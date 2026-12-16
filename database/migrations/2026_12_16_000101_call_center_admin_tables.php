<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Call Center ADMIN side: number-stock SIP inventory fields, seller
 * suspension flag, contact-lead name/note, and the admin audit log.
 * Additive only - seller tables keep working untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_numbers', function (Blueprint $t) {
            if (! Schema::hasColumn('call_numbers', 'provider')) {
                $t->string('provider', 80)->nullable();
            }
            if (! Schema::hasColumn('call_numbers', 'cost')) {
                $t->decimal('cost', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('call_numbers', 'sip_host')) {
                $t->string('sip_host', 160)->nullable();
            }
            if (! Schema::hasColumn('call_numbers', 'sip_username')) {
                $t->string('sip_username', 120)->nullable();
            }
            if (! Schema::hasColumn('call_numbers', 'sip_password')) {
                $t->text('sip_password')->nullable(); // encrypted cast
            }
            if (! Schema::hasColumn('call_numbers', 'acquired_at')) {
                $t->timestamp('acquired_at')->nullable();
            }
        });

        Schema::table('call_accounts', function (Blueprint $t) {
            if (! Schema::hasColumn('call_accounts', 'suspended_at')) {
                $t->timestamp('suspended_at')->nullable();
            }
        });

        Schema::table('call_package_leads', function (Blueprint $t) {
            if (! Schema::hasColumn('call_package_leads', 'name')) {
                $t->string('name', 120)->nullable();
            }
            if (! Schema::hasColumn('call_package_leads', 'note')) {
                $t->text('note')->nullable();
            }
        });

        if (! Schema::hasTable('call_admin_audit_logs')) {
            Schema::create('call_admin_audit_logs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('admin_user_id')->nullable()->index();
                $t->string('action', 60)->index();
                $t->text('text');
                $t->json('meta')->nullable();
                $t->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('call_admin_audit_logs');
        Schema::table('call_package_leads', function (Blueprint $t) {
            $t->dropColumn(array_filter(['name', 'note'], fn ($c) => Schema::hasColumn('call_package_leads', $c)));
        });
        Schema::table('call_accounts', function (Blueprint $t) {
            if (Schema::hasColumn('call_accounts', 'suspended_at')) {
                $t->dropColumn('suspended_at');
            }
        });
        Schema::table('call_numbers', function (Blueprint $t) {
            $cols = array_filter(
                ['provider', 'cost', 'sip_host', 'sip_username', 'sip_password', 'acquired_at'],
                fn ($c) => Schema::hasColumn('call_numbers', $c)
            );
            if ($cols) {
                $t->dropColumn(array_values($cols));
            }
        });
    }
};
