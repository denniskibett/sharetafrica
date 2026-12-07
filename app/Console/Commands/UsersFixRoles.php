<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

/**
 * Every person has a role from their onboarding state: waiting list, invited or part-way → waiting_list; active →
 * their chosen kind (individual, merchant, business, techie), else individual. Business wallets never get one.
 * Shows what it would do; --apply does it. Logged.
 */
class UsersFixRoles extends Command
{
    protected $signature = 'users:fix-roles {--apply : Give the roles (without it, only list them)}';

    protected $description = 'Give every account without a role the role its onboarding state calls for';

    public function handle(): int
    {
        $people = User::doesntHave('roles')->where('is_business_wallet', false)->orderBy('id')->get();
        $rows = $people->map(function (User $u) {
            $role = $u->onboarding_status === 'active'
                ? (in_array($u->intent, ['individual', 'merchant', 'business', 'techie'], true) ? $u->intent : 'individual')
                : 'waiting_list';

            return [$u->id, $u->name, $u->email, $u->onboarding_status, $role];
        });
        $this->table(['id', 'name', 'email', 'onboarding', 'role to give'], $rows->all());
        if (! $this->option('apply')) {
            $this->line($rows->count().' without a role. Run again with --apply to give them.');

            return self::SUCCESS;
        }
        foreach ($people as $i => $u) {
            $u->assignRole(Role::findOrCreate($rows[$i][4], 'web'));
        }
        \App\Security\Lockdown::log('roles given to accounts without one', ['users' => $rows->map(fn ($r) => [$r[0], $r[4]])->all()]);
        $this->info('Gave roles to '.$rows->count().' accounts.');

        return self::SUCCESS;
    }
}
