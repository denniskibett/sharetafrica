<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connecting a business wallet (docs/v2/INTEGRATION.md §6): an owner of the business approves the link for the business's
 * own Sharet account. A payout connection then needs a second person (owner or checker) before it is active, like a
 * payout batch. Additive: personal connections keep company_id null and one approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_connections', function (Blueprint $t) {
            $t->foreignId('company_id')->nullable()->after('account_user_id')->constrained()->nullOnDelete();   // set when a business wallet is connected
            $t->unsignedTinyInteger('approvals_needed')->default(1)->after('status');
            $t->json('approvals')->nullable()->after('approvals_needed');            // [{user_id, name, role, at}] for business wallets
            $t->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('api_connections', function (Blueprint $t) {
            $t->dropIndex(['company_id', 'status']);
            $t->dropConstrainedForeignId('company_id');
            $t->dropColumn(['approvals_needed', 'approvals']);
        });
    }
};
