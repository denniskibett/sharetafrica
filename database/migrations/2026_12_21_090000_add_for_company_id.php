<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** v2.33: a payment (and a saved payee, as its default) can be FOR one of the payer's businesses, so funds are never mixed. New nullable columns only: older code ignores them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ramp_orders', function (Blueprint $t) {
            $t->unsignedBigInteger('for_company_id')->nullable()->after('category');
            $t->index(['user_id', 'for_company_id']);
        });
        Schema::table('payees', function (Blueprint $t) {
            $t->unsignedBigInteger('for_company_id')->nullable()->after('tag');
        });
        Schema::table('scheduled_payments', function (Blueprint $t) {
            $t->unsignedBigInteger('for_company_id')->nullable()->after('tag');
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_payments', fn (Blueprint $t) => $t->dropColumn('for_company_id'));
        Schema::table('payees', fn (Blueprint $t) => $t->dropColumn('for_company_id'));
        Schema::table('ramp_orders', function (Blueprint $t) {
            $t->dropIndex(['user_id', 'for_company_id']);
            $t->dropColumn('for_company_id');
        });
    }
};
