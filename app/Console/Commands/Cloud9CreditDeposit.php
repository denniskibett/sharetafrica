<?php

namespace App\Console\Commands;

use App\Integrations\Cloud9\Cloud9Rail;
use App\Models\User;
use App\Ramp\RampOrders;
use Illuminate\Console\Command;

/**
 * Replays a payment to someone's own account number that the Cloud9 callback missed (e.g. it crashed): asks Cloud9
 * for the deposit, credits the owner of that account number, exactly as the callback would. Safe to run twice: a
 * deposit already booked is skipped. --dry-run shows what would happen.
 */
class Cloud9CreditDeposit extends Command
{
    protected $signature = 'cloud9:credit-deposit {deposit* : Cloud9 deposit id(s), e.g. P4EXZP7J} {--dry-run}';

    protected $description = 'Credit a missed payment to a person\'s own Cloud9 account number';

    public function handle(Cloud9Rail $rail, RampOrders $orders): int
    {
        $failed = false;
        foreach ($this->argument('deposit') as $id) {
            $deposit = $rail->http()->get('payin/deposits/'.$id.'/')->json();
            $account = (int) ($deposit['paybill_account']['account'] ?? 0);
            $user = $account ? User::where('cloud9_account', $account)->first() : null;
            $line = $id.': KES '.($deposit['amount'] ?? '?').' '.($deposit['status'] ?? '?').' to account '.($account ?: 'none');
            if (! $user) {
                $this->error($line.' · nobody has this account number: place it from Reconciliation instead');
                $failed = true;

                continue;
            }
            $result = Cloud9Rail::result($deposit, 'collect');
            if ($result->status !== 'succeeded') {
                $this->warn($line.' · Cloud9 says it did not succeed: nothing to credit');

                continue;
            }
            if ($this->option('dry-run')) {
                $this->info($line.' · would credit '.$user->name.' ('.$user->sharet_id.')');

                continue;
            }
            $order = $orders->creditPaybill($user, $deposit, $result);
            $this->info($line.' · '.($order ? 'credited to '.$user->name.' ('.$user->sharet_id.'), order '.$order->sharetReference() : 'already booked: skipped'));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
