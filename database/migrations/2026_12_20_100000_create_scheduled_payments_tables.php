<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** v2.32: scheduled payments (auto-pay and remind-me). The ledger stays the record of money: a run only points at its order. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('payee_id')->nullable()->constrained('payees')->nullOnDelete();
            $t->string('payee_name', 80);                 // kept when the payee is deleted
            $t->string('dest_type', 16);
            $t->json('destination');
            $t->unsignedBigInteger('amount');             // cents
            $t->string('tag', 16)->default('personal');
            $t->string('category', 32)->nullable();
            $t->string('frequency', 24);                  // once | weekly | every_n_weeks | monthly_day | last_day_of_month
            $t->unsignedTinyInteger('interval')->default(1);
            $t->unsignedTinyInteger('day')->nullable();   // day of month for monthly_day (31 = last day)
            $t->date('start_date');
            $t->string('end_mode', 12)->default('never'); // never | after_n | on_date
            $t->unsignedSmallInteger('end_after')->nullable();
            $t->date('end_date')->nullable();
            $t->string('mode', 12);                       // auto_pay | remind_me
            $t->timestamp('pin_approved_at')->nullable(); // the PIN was checked once at setup: only that it happened is kept
            $t->dateTime('next_run_at')->nullable();      // 08:00 Nairobi on the next date, stored in UTC
            $t->string('status', 12)->default('active');  // active | paused | ended
            $t->string('paused_reason', 40)->nullable();  // user | account_restricted
            $t->timestamp('pause_notified_at')->nullable();
            $t->date('notified_for')->nullable();         // the day-before notice already sent for this date
            $t->unsignedSmallInteger('failure_count')->default(0);
            $t->timestamps();
            $t->index(['status', 'next_run_at']);
        });

        Schema::create('scheduled_payment_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scheduled_payment_id')->constrained()->cascadeOnDelete();
            $t->date('run_date');
            $t->string('status', 12)->default('pending'); // pending | paying | paid | reminded | missed | skipped
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('next_attempt_at')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('failure', 200)->nullable();
            $t->timestamp('notified_at')->nullable();
            $t->timestamps();
            $t->unique(['scheduled_payment_id', 'run_date']);   // a retry can never pay a date twice
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_payment_runs');
        Schema::dropIfExists('scheduled_payments');
    }
};
