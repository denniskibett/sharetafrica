<?php

namespace App\Ramp;

use App\Integrations\Rails;
use App\Ledger\Ledger;
use App\Ledger\Money;
use App\Models\RailOutsideMove;
use App\Models\RampOrder;
use App\Models\UnmatchedDeposit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Money that reaches Sharet's paybill or Cloud9 wallet outside a Sharet payment: every shilling is registered with who
 * paid it. Matched to a person by its account reference (phone, Sharet ID, @name) → their wallet. Not matched → booked at
 * once into the rail and suspense (2900): real, never lost, never spendable, until staff place it with a reason.
 */
final class MoneyIn
{
    public const PLACE_AS = ['customer' => 'A customer\'s wallet', 'rail_move' => 'A move between Sharet\'s rails (outside Sharet)', 'owner' => 'Owner funds'];

    public function __construct(private Ledger $ledger, private Rails $rails) {}

    /** The person an account reference names: an @name, a Sharet ID, or a phone number. */
    public static function match(?string $ref): ?User
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        if (str_starts_with($ref, '@') && ($u = \App\Support\Handle::find($ref))) {
            return $u;
        }
        if ($u = User::where('sharet_id', strtoupper(str_replace(' ', '', $ref)))->first()) {
            return $u;
        }
        $d = preg_replace('/\D/', '', $ref);
        if (preg_match('/^(?:254|0)?([17]\d{8})$/', $d, $m)) {
            return User::whereIn('phone', ['0'.$m[1], '254'.$m[1], '+254'.$m[1]])->where('is_business_wallet', false)->first();
        }

        return \App\Support\Handle::find('@'.$ref);
    }

    /** Sharet's own paybills: money from one of them is a move between Sharet's rails, not a customer's. */
    public static function ownPaybills(): array
    {
        $card = \App\Services\Integrations::mpesa()[0]?->credentials['shortcode'] ?? null;

        return array_values(array_unique(array_filter(array_merge(config('rails.own_paybills', []), [$card]))));
    }

    /** Book money nobody could be matched to into the rail and suspense, and queue it for staff. Idempotent per rail id. */
    public function unmatched(string $rail, string $providerRef, int $cents, array $details): UnmatchedDeposit
    {
        return DB::transaction(function () use ($rail, $providerRef, $cents, $details) {
            $existing = UnmatchedDeposit::where('rail', $rail)->where('provider_reference', $providerRef)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            $payer = mb_substr((string) ($details['payer'] ?? ''), 0, 120);
            $fromOwn = collect(self::ownPaybills())->contains(fn ($code) => $code !== '' && str_contains($payer.' '.($details['account_reference'] ?? ''), (string) $code));
            $row = UnmatchedDeposit::create([
                'rail' => $rail, 'provider_reference' => $providerRef, 'receipt' => $details['receipt'] ?? null, 'amount' => $cents,
                'payer' => $payer, 'account_reference' => mb_substr((string) ($details['account_reference'] ?? ''), 0, 80) ?: null,
                'suggested' => $fromOwn ? 'rail_move' : ($details['suggested'] ?? null),
                'why_unmatched' => mb_substr((string) ($details['why'] ?? 'No account reference names a Sharet account'), 0, 160),
                'raw' => $details['raw'] ?? null,
            ]);
            $this->ledger->post("unmatched:{$rail}:{$providerRef}", 'unmatched_in', [
                Ledger::debit($this->ledger->account($this->rails->account($rail, 'collect')), $cents),
                Ledger::credit($this->ledger->account('2900'), $cents),
            ], ['memo' => 'Money in waiting to be placed · '.($payer ?: 'unknown payer').($row->receipt ? ' · '.$row->receipt : '')]);
            \Illuminate\Support\Facades\Log::warning('Money in waiting to be placed', ['rail' => $rail, 'ref' => $providerRef, 'cents' => $cents, 'suggested' => $row->suggested]);

            return $row;
        });
    }

    /** Staff say whose it is (with a reason): out of suspense to a wallet, to the other rail (logged outside Sharet), or owner funds. */
    public function place(UnmatchedDeposit $d, string $as, ?User $customer, string $reason, ?User $by): UnmatchedDeposit
    {
        if (! isset(self::PLACE_AS[$as])) {
            throw ValidationException::withMessages(['as' => 'Choose where it goes.']);
        }
        if (mb_strlen(trim($reason)) < 10) {
            throw ValidationException::withMessages(['reason' => 'Say why, in at least 10 characters.']);
        }
        if ($as === 'customer' && ! $customer) {
            throw ValidationException::withMessages(['customer' => 'No Sharet account has that phone, Sharet ID or @name.']);
        }

        return DB::transaction(function () use ($d, $as, $customer, $reason, $by) {
            $d = UnmatchedDeposit::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->status !== 'open') {
                throw ValidationException::withMessages(['as' => 'This money was already placed.']);
            }
            $railAccount = $this->ledger->account($this->rails->account($d->rail, 'collect'));
            $suspense = $this->ledger->account('2900');
            $key = "unmatched:{$d->rail}:{$d->provider_reference}:placed";
            $memo = 'Placed by '.($by?->name ?? 'staff').': '.$reason;
            if ($as === 'customer') {
                $this->ledger->post($key, 'unmatched_placed', [Ledger::debit($suspense, $d->amount), Ledger::credit($this->ledger->account('2100', $customer), $d->amount)], ['memo' => $memo]);
                RampOrder::create([
                    'uuid' => (string) Str::uuid(), 'user_id' => $customer->id, 'rail' => $d->rail, 'destination_type' => 'wallet',
                    'destination' => ['wallet' => 'Sharet wallet', 'via' => 'paybill', 'from' => mb_substr((string) $d->payer, 0, 80)], 'payer_phone' => RampOrders::payerPhone($d->payer), 'funding' => 'mpesa',
                    'amount' => $d->amount, 'fee' => 0, 'excise' => 0, 'rounding' => 0, 'total' => $d->amount, 'currency' => config('ledger.currency'),
                    'status' => 'paid', 'quote_expires_at' => now(),
                    'timeline' => [['at' => now()->toIso8601String(), 'text' => 'Paid to Sharet from M-PESA'.($d->receipt ? ' · M-PESA '.$d->receipt : '').' · added to your wallet']],
                ]);
            } elseif ($as === 'rail_move') {
                // Not Sharet's ledger: undo the booking, and log the move with the flag "outside Sharet"
                $this->ledger->post($key, 'unmatched_placed', [Ledger::debit($suspense, $d->amount), Ledger::credit($railAccount, $d->amount)], ['memo' => $memo]);
                [$from, $to] = $d->rail === 'cloud9' ? ['1120', '1160'] : ['1160', '1110'];
                RailOutsideMove::create(['from_account' => $from, 'to_account' => $to, 'amount' => $d->amount, 'reason' => mb_substr($reason, 0, 300),
                    'references' => mb_substr(trim(($d->receipt ?? '').' '.$d->provider_reference), 0, 200), 'recorded_by' => $by?->id,
                    'meta' => \App\Support\Provenance::capture(['from_unmatched_deposit' => $d->id])]);
                \App\Integrations\RailFloat::forget();
            } else {
                $this->ledger->post($key, 'unmatched_placed', [Ledger::debit($suspense, $d->amount), Ledger::credit($this->ledger->account('3100'), $d->amount)], ['memo' => $memo]);
            }
            $d->forceFill(['status' => 'placed', 'placed_as' => $as, 'placed_user_id' => $customer?->id, 'reason' => mb_substr($reason, 0, 300),
                'placed_by' => $by?->id, 'placed_at' => now(), 'placed_meta' => \App\Support\Provenance::capture(['placed_as' => $as, 'customer_id' => $customer?->id])])->save();
            \App\Security\Lockdown::log('money in placed', ['deposit' => $d->id, 'as' => $as, 'customer' => $customer?->id, 'cents' => $d->amount]);

            return $d;
        });
    }

    public static function label(UnmatchedDeposit $d): string
    {
        return 'KES '.Money::format($d->amount).' · '.($d->rail === 'cloud9' ? 'Cloud9' : "Sharet's paybill");
    }
}
