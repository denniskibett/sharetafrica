<?php

namespace App\Support;

use App\Ledger\Ledger;
use App\Models\MessageLog;

/**
 * Every SMS is an expense (you decided, 15 Dec): when KenyaSMS reports a message's cost, it is booked once:
 * Dr 5140 SMS messages / Cr 1170 KenyaSMS prepaid credit, with the message, its parts and the recipient in the journal.
 * Buying SMS credit is the other side: php artisan sms:credit <shillings> (Dr 1170 / Cr the account that paid).
 */
final class SmsCost
{
    public static function book(MessageLog $log): bool
    {
        $cents = (int) ($log->meta['cost_cents'] ?? 0);
        if ($log->channel !== 'sms' || $cents <= 0 || ($log->meta['cost_booked'] ?? false)) {
            return false;
        }
        try {
            $ledger = app(Ledger::class);
            $j = $ledger->post('sms-cost:'.$log->id, 'sms_cost', [
                Ledger::debit($ledger->account('5140'), $cents),
                Ledger::credit($ledger->account('1170'), $cents),
            ], ['memo' => 'SMS to '.$log->to.' · '.($log->meta['parts'] ?? 1).' part(s) · '.($log->kind ?? 'message'),
                'source_type' => 'message_log', 'source_id' => $log->id,
                'meta' => ['provider' => 'kenyasms', 'message_id' => $log->provider_id, 'parts' => $log->meta['parts'] ?? null, 'status' => $log->status]]);
            $log->forceFill(['meta' => array_merge($log->meta ?? [], ['cost_booked' => $j->uuid])])->save();

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
