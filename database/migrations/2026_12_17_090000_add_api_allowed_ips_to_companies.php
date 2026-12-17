<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One list of server addresses per business (17 Dec): every live API call from any of its keys must come from one of
 * them, or it is refused. Filled from the lists its keys already had, so businesses already set up carry on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->json('api_allowed_ips')->nullable();   // ["41.90.12.7", "196.201.0.0/16"]
        });
        DB::table('api_keys')->whereNotNull('company_id')->whereNotNull('allowed_ips')->get(['company_id', 'allowed_ips'])
            ->groupBy('company_id')->each(function ($keys, $companyId) {
                $ips = $keys->flatMap(fn ($k) => (array) json_decode((string) $k->allowed_ips, true))->filter()->unique()->values()->all();
                $ips && DB::table('companies')->where('id', $companyId)->update(['api_allowed_ips' => json_encode($ips)]);
            });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('api_allowed_ips'));
    }
};
