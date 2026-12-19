<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Saved payees (v2.28): who a person pays and why. Reporting only: the ledger stays the record of money. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('type', 16);                  // sharet | phone | paybill | till | bank
            $t->json('destination');                 // the same shape a payment sends
            $t->string('dest_key', 120);             // one saved payee per destination
            $t->string('name', 80);
            $t->string('category', 32)->nullable();  // Rent, Stock, Salary, School fees, Family, Utilities, Transport, Food, Other
            $t->string('tag', 16)->default('personal');   // personal | business
            $t->boolean('pinned')->default(false);
            $t->unsignedInteger('times_paid')->default(0);
            $t->unsignedBigInteger('last_amount')->nullable();   // cents
            $t->timestamp('last_paid_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'type', 'dest_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payees');
    }
};
