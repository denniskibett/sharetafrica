<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** v2.32: every outgoing payment carries Personal/Business and what it was for (budgets, Activity filters, business statement). Older code ignores the columns. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ramp_orders', function (Blueprint $t) {
            $t->string('tag', 16)->nullable()->after('note');        // personal | business (null = before v2.32: read from the saved payee)
            $t->string('category', 32)->nullable()->after('tag');
            $t->index(['user_id', 'tag']);
        });
    }

    public function down(): void
    {
        Schema::table('ramp_orders', function (Blueprint $t) {
            $t->dropIndex(['user_id', 'tag']);
            $t->dropColumn(['tag', 'category']);
        });
    }
};
