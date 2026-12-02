<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every SMS and email Sharet sends, with its two times (you asked, 2 Dec): when it was triggered and when it reached
 * the recipient. SMS: KenyaSMS's own status (asked by message id, it has no delivery callback). Email: the moment the
 * recipient's mail server (Gmail…) accepted it, read from this server's mail log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_logs', function (Blueprint $t) {
            $t->id();
            $t->string('channel', 8);                  // sms | email
            $t->string('to', 191);
            $t->string('kind', 64)->nullable();        // what it was about: sms:<order>:paid, a subject…
            $t->string('preview', 191)->nullable();
            $t->foreignId('ramp_order_id')->nullable()->index();
            $t->string('provider_id', 191)->nullable()->index();   // KenyaSMS message id; the mail service's queue id
            $t->string('status', 16)->default('triggered');        // triggered | accepted | delivered | failed | expired
            $t->string('error', 255)->nullable();
            $t->timestamp('triggered_at')->nullable();
            $t->timestamp('accepted_at')->nullable();   // the provider took it (KenyaSMS, our mail service)
            $t->timestamp('delivered_at')->nullable();  // it reached the phone / the recipient's mail server
            $t->unsignedSmallInteger('checks')->default(0);
            $t->timestamp('last_checked_at')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->index(['channel', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_logs');
    }
};
