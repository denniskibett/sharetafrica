<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card money not yet sent out, per person (19 Dec): a personal card top-up lands in full, and Sharet's 0.5% is taken
 * when that money leaves Sharet. Cents.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'card_funded')) {
            Schema::table('users', fn (Blueprint $t) => $t->unsignedBigInteger('card_funded')->default(0));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'card_funded')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('card_funded'));
        }
    }
};
