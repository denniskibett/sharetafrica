<?php

namespace App\Support;

use App\Integrations\Sms\Sms;
use App\Ledger\Money;
use App\Models\RampOrder;
use App\Models\User;

/**
 * SMS to customers as a payment moves (Sms: KenyaSMS only, sender SHARETENT), alongside the M-PESA prompt and the emailed receipt (Receipt):
 * - the prompt went out: approve it on your phone
 * - finished: paid / added to wallet / not paid / refunded, with the reference
 * - an @name transfer: the person paid gets their own message
 * Sent after the database commits, once per payment and status (KenyaSMS idempotency key); a failure never touches money.
 */
final class CustomerMessages
{
    public static function order(RampOrder $o): void
    {
        $p = $o->present();
        $payerPhone = self::phone($o->payer_phone);
        // Paid to their own account number: M-PESA often hides who paid, and the money is theirs either way, so the
        // message goes to the account holder's own phone (19 Dec: such credits went out with no SMS at all)
        if (($o->destination['via'] ?? null) === 'account_number' && $o->user && ! $o->user->is_business_wallet) {
            $payerPhone = self::phone($o->user->phone) ?? $payerPhone;
        }
        // Their name and balance only when the SMS goes to the account holder (not to someone else paying for them)
        $holder = $o->user && $payerPhone && self::phone($o->user->phone) === $payerPhone ? $o->user : null;
        $hi = ($name = SmsText::firstName($holder)) ? "Hi {$name}, " : 'Hi, ';
        $balance = $holder && ! $holder->is_business_wallet ? 'Current balance: '.SmsText::kes(app(\App\Ramp\RampOrders::class)->walletBalance($holder)) : null;
        // Both references the customer can quote: Sharet's, and the network's own (M-PESA receipt, bank, card). The
        // rail's internal id (Cloud9's) never goes out: staff see it on Payment rails › Activity.
        $net = $o->networkReference();
        $refs = ['Ref: '.$o->sharetReference(), $net ? "{$net['network']}: {$net['ref']}" : null];
        $what = in_array($o->destination_type, ['paybill', 'till', 'bank'], true) ? 'payment' : 'transfer';
        $to = $o->recipient();
        if ($o->recipient_user_id && ($r = User::find($o->recipient_user_id))) {
            $to = $r->name.($r->handle ? " (@{$r->handle})" : '');   // a Sharet transfer: their name, then their @name
        }

        $lines = match ($o->status) {
            // paid to their own account number: the money has already arrived, there is no prompt to answer
            'collecting' => ($o->destination['via'] ?? null) === 'account_number' ? [] : [
                $hi.'please enter your M-PESA PIN to '.($p['top_up'] ? 'add '.SmsText::kes($o->total).' to your Sharet wallet.' : 'pay '.SmsText::kes($o->total)." to {$to}."),
                'Ref: '.$o->sharetReference(),
                "Didn't ask for this? Just ignore the prompt.",
            ],
            'paid' => match (true) {
                $p['top_up'] => [$hi.SmsText::kes($o->amount).' is now in your Sharet wallet.', $balance, ...$refs, SmsText::close($holder)],
                $p['transfer'] => [$hi.'your transfer of '.SmsText::kes($o->amount)." to {$to} was successful.", $balance, ...$refs, SmsText::close($holder)],
                default => [$hi."your {$what} of ".SmsText::kes($o->amount)." to {$to} was successful.",
                    $o->total > $o->amount ? 'Fee: '.SmsText::kes($o->total - $o->amount) : null, $balance, ...$refs, SmsText::close($holder)],
            },
            'failed' => $o->failure && str_contains($o->failure, 'wallet instead') ? [] : [
                $hi."your {$what} of ".SmsText::kes($o->total).($p['top_up'] ? '' : " to {$to}").' did not go through'.($o->failure ? ' ('.rtrim($o->failure, '.').')' : '').'.',
                'Nothing was taken.',
                'Ref: '.$o->sharetReference(),
            ],
            'refunded' => [
                $hi.SmsText::kes($o->total).' is back '.($o->funding === 'wallet' ? 'in your Sharet wallet' : 'on your M-PESA')." - we could not deliver it to {$to}.",
                $o->funding === 'wallet' ? $balance : null,
                ...$refs,
            ],
            default => [],
        };
        if ($lines && $payerPhone) {
            Sms::send($payerPhone, SmsText::lines($lines), "sms:{$o->uuid}:{$o->status}");
        }

        // the person paid on an @name transfer
        if ($o->status === 'paid' && $p['transfer'] && ($to = User::find($o->recipient_user_id)) && ($phone = self::phone($to->phone))) {
            $from = '@'.($o->sender?->handle ?? 'sharet');
            Sms::send($phone, SmsText::lines([
                (($n = SmsText::firstName($to)) ? "Hi {$n}, " : 'Hi, ').'you have received '.SmsText::kes($o->amount)." from {$from}.",
                'Current balance: '.SmsText::kes(app(\App\Ramp\RampOrders::class)->walletBalance($to)),
                'Ref: '.$o->sharetReference(),
                SmsText::close($to),
            ]), "sms:{$o->uuid}:received");
        }
    }

    /** 2547… from whatever is on file, or null when it isn't a usable Kenyan mobile number. */
    private static function phone(?string $raw): ?string
    {
        try {
            return filled($raw) ? \App\Ramp\Destination::phone((string) $raw) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
