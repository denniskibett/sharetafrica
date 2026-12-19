<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** v2.32: budgets (Fun, Monthly, Business spending limits; Savings target) and the savings pot's movements. The pot's money is ledger account 2120. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 12);                        // fun | monthly | business | savings
            $t->string('name', 40);
            $t->unsignedBigInteger('amount');              // cents: monthly limit, or the monthly savings target
            $t->json('categories')->nullable();            // categories that count (null = all of its tag)
            $t->string('rhythm', 8)->default('monthly');   // savings reminders: weekly | monthly | off
            $t->boolean('round_ups')->default(false);      // savings: round each wallet payment up to the next KES 10
            $t->json('notified')->nullable();              // {"2026-12": [80, 100]}: alerts already sent this month
            $t->timestamp('last_reminded_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'kind']);
        });

        Schema::create('savings_moves', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('direction', 4);                    // in | out
            $t->unsignedBigInteger('amount');              // cents
            $t->string('source', 12)->default('manual');   // manual | roundup
            $t->unsignedBigInteger('order_id')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_moves');
        Schema::dropIfExists('budgets');
    }
};
