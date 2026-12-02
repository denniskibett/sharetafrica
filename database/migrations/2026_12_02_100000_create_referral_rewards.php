<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Referral cashback (you decided, 2 Dec): the person who invited someone earns 50% of what Sharet kept (its markup, by
 * the rail the money left on) on each payment their invited friend makes. Earned per payment here, paid into their
 * wallet once a day (one credit, one activity line). At most 20 rewarded friends per inviter per month; both ID-verified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_rewards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('referrer_id')->index();
            $t->foreignId('referee_id');
            $t->foreignId('ramp_order_id')->unique();     // one reward per payment, ever
            $t->string('rail', 16);
            $t->bigInteger('sharet_kept');                // cents Sharet kept on the payment
            $t->bigInteger('cashback');                   // cents earned (50%)
            $t->string('month', 7);                       // YYYY-MM (Nairobi) the friend counts towards
            $t->string('status', 12)->default('earned');  // earned | paid
            $t->foreignId('paid_order_id')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->index(['referrer_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_rewards');
    }
};
