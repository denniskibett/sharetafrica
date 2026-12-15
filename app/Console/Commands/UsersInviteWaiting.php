<?php

namespace App\Console\Commands;

use App\Mail\SharetMail;
use App\Models\User;
use App\Models\WaitingListEntry;
use App\Support\Outbox;
use Illuminate\Console\Command;

/**
 * Sharet opened to the public (15 Dec): everyone still on the waiting list is invited at once, and emailed the same
 * "you are invited" email as the Invite button. Lists them first; --send invites and emails. Logged.
 */
class UsersInviteWaiting extends Command
{
    protected $signature = 'users:invite-waiting {--send : Invite and email them (without it, only list them)}';

    protected $description = 'Invite everyone on the waiting list to finish setting up';

    public function handle(): int
    {
        $people = User::where('onboarding_status', 'waiting_list')->where('is_business_wallet', false)->orderBy('id')->get();
        $this->table(['id', 'name', 'email', 'joined'], $people->map(fn ($u) => [$u->id, $u->name, $u->email, $u->created_at?->toDateString()])->all());
        if (! $this->option('send')) {
            $this->line($people->count().' on the waiting list. Run again with --send to invite and email them.');

            return self::SUCCESS;
        }
        foreach ($people as $u) {
            $u->update(['onboarding_status' => 'invited', 'invited_at' => now()]);
            WaitingListEntry::where('user_id', $u->id)->update(['status' => 'invited', 'invited_at' => now()]);
            Outbox::later($u->email, SharetMail::invited($u));
        }
        \App\Security\Lockdown::log('waiting list invited (sign-up opened)', ['users' => $people->pluck('id')->all()]);
        $this->info('Invited and emailed '.$people->count().' people.');

        return self::SUCCESS;
    }
}
