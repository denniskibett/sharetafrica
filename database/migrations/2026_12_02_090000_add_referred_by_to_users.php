<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who invited whom: set when someone signs up through a person's invite link (sharet.africa/j/<their @name>). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->foreignId('referred_by')->nullable()->index();
            $t->timestamp('referred_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['referred_by', 'referred_at']);
        });
    }
};
