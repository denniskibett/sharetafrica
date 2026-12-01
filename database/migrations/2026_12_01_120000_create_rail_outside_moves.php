<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money moved between rails on the rails' own dashboards (e.g. Cloud9 → Sharet's paybill) never enters Sharet's ledger
 * (you decided, 1 Dec): it is logged here with the flag "outside Sharet" and a reason. How much a rail can pay out is
 * read live from the rail (Cloud9), or from the books plus this log (the paybill), so the rail accounts in the books
 * only carry what Sharet itself moved and may go below zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rail_outside_moves', function (Blueprint $t) {
            $t->id();
            $t->string('from_account', 8);      // ledger code of the rail money left (1160, 1110, 1120…)
            $t->string('to_account', 8);
            $t->bigInteger('amount');           // cents that arrived
            $t->bigInteger('charge')->default(0);   // cents the sending rail charged on top
            $t->string('flag', 32)->default('outside_sharet');
            $t->string('reason', 300);
            $t->string('references', 200)->nullable();
            $t->foreignId('recorded_by')->nullable();
            $t->json('meta')->nullable();       // who, where, when (Provenance), and the rails' balances at the time
            $t->timestamps();
        });
        DB::table('ledger_accounts')->whereIn('code', ['1160', '1110', '1120'])->update(['allow_negative' => true]);
    }

    public function down(): void
    {
        Schema::dropIfExists('rail_outside_moves');
        DB::table('ledger_accounts')->whereIn('code', ['1160', '1110', '1120'])->update(['allow_negative' => false]);
    }
};
