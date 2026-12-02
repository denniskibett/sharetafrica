<?php

namespace App\Referrals;

use App\Ledger\Ledger;
use App\Ledger\Money;
use App\Models\ReferralReward;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\Revenue;
use App\Support\Kyc;
use App\Support\Provenance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Referral cashback: someone signs up through a person's invite link (sharet.africa/j/<@name>); from then on, each
 * payment the friend makes earns the inviter 50% of what Sharet kept on it (Revenue::split: Sharet's markup and fee
 * after the partner's charge and excise, by the rail the money left on). Paid from Sharet's own money (5200), never a
 * customer's. Guards: both ID-verified, different ID numbers and phones, at most 20 rewarded friends a month per inviter.
 */
final class Referrals
{
    public const SHARE_PERCENT = 50;

    public const FRIENDS_PER_MONTH = 20;

    /** A payment finished: record what the inviter earned on it (once). Never throws: a reward must not touch a payment. */
    public static function earn(RampOrder $o): ?ReferralReward
    {
        try {
            if ($o->status !== 'paid' || ($o->destination['via'] ?? null) === 'referral_cashback') {
                return null;
            }
            $friend = $o->user;
            $inviter = $friend?->referred_by ? User::find($friend->referred_by) : null;
            if (! $inviter || $friend->is_business_wallet || ! self::eligible($inviter, $friend)) {
                return null;
            }
            $split = Revenue::split($o);
            $cashback = intdiv(max(0, $split['sharet']) * self::SHARE_PERCENT, 100);
            if ($cashback < 1) {
                return null;
            }
            $month = now('Africa/Nairobi')->format('Y-m');

            return DB::transaction(function () use ($o, $friend, $inviter, $split, $cashback, $month) {
                User::whereKey($inviter->id)->lockForUpdate()->first();   // one inviter at a time: the monthly cap holds
                if (ReferralReward::where('ramp_order_id', $o->id)->exists()) {
                    return null;
                }
                $friends = ReferralReward::where('referrer_id', $inviter->id)->where('month', $month)->distinct()->pluck('referee_id');
                if (! $friends->contains($friend->id) && $friends->count() >= self::FRIENDS_PER_MONTH) {
                    return null;   // this month's 20 friends are already rewarded
                }

                return ReferralReward::create([
                    'referrer_id' => $inviter->id, 'referee_id' => $friend->id, 'ramp_order_id' => $o->id, 'rail' => $split['rail'],
                    'sharet_kept' => $split['sharet'], 'cashback' => $cashback, 'month' => $month,
                    'meta' => Provenance::capture(['order' => $o->sharetReference(), 'moved' => $split['moved'], 'partner_kept' => $split['partner'],
                        'excise' => $split['excise'], 'share_percent' => self::SHARE_PERCENT]),
                ]);
            });
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Both ID-verified, and not the same person twice (ID number, phone). */
    public static function eligible(User $inviter, User $friend): bool
    {
        if ($inviter->id === $friend->id || ! self::verified($inviter) || ! self::verified($friend)) {
            return false;
        }
        $id = fn (User $u) => preg_replace('/\W/', '', strtoupper((string) (Kyc::data($u)['id_number'] ?? '')));
        $phone = fn (User $u) => substr(preg_replace('/\D/', '', (string) $u->phone), -9);

        return ($id($inviter) === '' || $id($inviter) !== $id($friend)) && $phone($inviter) !== $phone($friend);
    }

    public static function verified(User $u): bool
    {
        return filled($u->kyc_level) && $u->kyc_level !== 'none' && ! $u->is_business_wallet;
    }

    /** Once a day: each inviter's earned cashback goes into their wallet as one credit with one activity line. */
    public static function pay(): int
    {
        $paid = 0;
        $ledger = app(Ledger::class);
        ReferralReward::where('status', 'earned')->select('referrer_id')->distinct()->pluck('referrer_id')->each(function ($referrerId) use ($ledger, &$paid) {
            DB::transaction(function () use ($referrerId, $ledger, &$paid) {
                $rows = ReferralReward::where('referrer_id', $referrerId)->where('status', 'earned')->lockForUpdate()->get();
                $inviter = User::find($referrerId);
                $total = (int) $rows->sum('cashback');
                if (! $inviter || $total < 1) {
                    return;
                }
                $friends = $rows->pluck('referee_id')->unique()->count();
                $order = RampOrder::create([
                    'uuid' => (string) Str::uuid(), 'user_id' => $inviter->id, 'rail' => 'internal', 'destination_type' => 'wallet',
                    'destination' => ['wallet' => 'Sharet wallet', 'via' => 'referral_cashback', 'from' => 'Sharet referral cashback'],
                    'payer_phone' => (string) $inviter->phone, 'funding' => 'wallet',
                    'amount' => $total, 'fee' => 0, 'excise' => 0, 'rounding' => 0, 'total' => $total, 'currency' => config('ledger.currency'),
                    'status' => 'paid', 'quote_expires_at' => now(),
                    'timeline' => [['at' => now()->toIso8601String(), 'text' => 'Referral cashback: '.$rows->count().' '.Str::plural('payment', $rows->count()).' by '.$friends.' '.Str::plural('friend', $friends).' you invited']],
                ]);
                $ledger->post('referral-cashback:'.$order->uuid, 'referral_cashback', [
                    \App\Ledger\Ledger::debit($ledger->account('5200'), $total),
                    \App\Ledger\Ledger::credit($ledger->account('2100', $inviter), $total),
                ], ['source' => $order, 'memo' => 'Referral cashback to '.$inviter->name.' · KES '.Money::format($total),
                    'meta' => Provenance::capture(['rewards' => $rows->pluck('id')->all(), 'orders' => $rows->pluck('ramp_order_id')->all(), 'friends' => $friends])]);
                ReferralReward::whereIn('id', $rows->pluck('id'))->update(['status' => 'paid', 'paid_order_id' => $order->id]);
                $paid++;
            });
        });

        return $paid;
    }
}
