<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money that reached Sharet's paybill or Cloud9 wallet and could not be matched to a person (no account reference that
 * names one, a paybill to paybill transfer, C2B while paused). It is booked into the rail and suspense (2900) at once,
 * so nothing is lost and none of it is spendable, and waits here until staff place it with a reason: a customer's
 * wallet, a move between rails (logged outside Sharet), or owner funds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unmatched_deposits', function (Blueprint $t) {
            $t->id();
            $t->string('rail', 16);
            $t->string('provider_reference', 64);
            $t->string('receipt', 64)->nullable();       // the network's own reference (M-PESA)
            $t->bigInteger('amount');                    // cents
            $t->string('payer', 120)->nullable();        // phone or name as the rail gave it
            $t->string('account_reference', 80)->nullable();
            $t->string('suggested', 16)->nullable();     // customer | rail_move | owner: what it looks like
            $t->string('why_unmatched', 160)->nullable();
            $t->json('raw')->nullable();
            $t->string('status', 16)->default('open');   // open | placed
            $t->string('placed_as', 16)->nullable();
            $t->foreignId('placed_user_id')->nullable(); // the customer credited
            $t->string('reason', 300)->nullable();
            $t->foreignId('placed_by')->nullable();
            $t->timestamp('placed_at')->nullable();
            $t->json('placed_meta')->nullable();         // who, where, when (Provenance)
            $t->timestamps();
            $t->unique(['rail', 'provider_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unmatched_deposits');
    }
};
