<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('team_tasks')) {
            Schema::create('team_tasks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->index();
                $table->string('title', 255);
                $table->text('description')->nullable();
                $table->string('status', 30)->default('todo'); // todo, in_progress, waiting, done
                $table->string('priority', 20)->default('normal'); // urgent, high, normal, low
                $table->string('category', 40)->nullable(); // order, delivery, customer, inventory, general
                $table->unsignedBigInteger('assignee_user_id')->nullable()->index();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->timestamp('due_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->text('completion_note')->nullable();
                $table->integer('sort_order')->default(0);
                $table->timestamps();

                $table->index(['business_id', 'status']);
                $table->index(['business_id', 'assignee_user_id', 'status']);
                $table->index(['business_id', 'due_at']);
            });
        }

        if (! Schema::hasTable('follow_ups')) {
            Schema::create('follow_ups', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_id')->index();
                $table->string('customer_name', 160);
                $table->string('customer_phone', 40)->nullable();
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->string('type', 40)->default('callback'); // callback, order_confirm, payment_due, delivery_check, reorder, general
                $table->string('channel', 30)->default('phone'); // phone, whatsapp, messenger, sms
                $table->string('priority', 20)->default('normal'); // urgent, high, normal
                $table->string('status', 30)->default('scheduled'); // scheduled, completed, missed, cancelled
                $table->string('outcome', 40)->nullable(); // answered, no_answer, busy, callback_requested, confirmed, cancelled, converted
                $table->text('notes')->nullable();
                $table->text('outcome_note')->nullable();
                $table->unsignedBigInteger('assignee_user_id')->nullable()->index();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('scheduled_at');
                $table->timestamp('completed_at')->nullable();
                $table->unsignedBigInteger('next_follow_up_id')->nullable();
                $table->timestamps();

                $table->index(['business_id', 'status', 'scheduled_at']);
                $table->index(['business_id', 'assignee_user_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_ups');
        Schema::dropIfExists('team_tasks');
    }
};
