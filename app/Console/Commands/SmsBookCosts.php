<?php

namespace App\Console\Commands;

use App\Integrations\Sms\KenyaSms;
use App\Models\MessageLog;
use App\Support\SmsCost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Book the cost of SMS already sent (from before SMS was an expense): asks KenyaSMS for each message's status and
 * cost, marks it delivered or failed, and books Dr 5140 / Cr 1170 once per message. Safe to run again.
 */
class SmsBookCosts extends Command
{
    protected $signature = 'sms:book-costs';

    protected $description = 'Book the KenyaSMS cost of every SMS not booked yet';

    public function handle(): int
    {
        [$url, $key] = KenyaSms::settings();
        $booked = 0;
        $cents = 0;
        MessageLog::where('channel', 'sms')->whereNotNull('provider_id')->orderBy('id')->get()
            ->reject(fn ($l) => $l->meta['cost_booked'] ?? false)
            ->each(function (MessageLog $log) use ($url, $key, &$booked, &$cents) {
                $res = Http::timeout(15)->acceptJson()->withToken($key)->get($url.'/sms/status/'.$log->provider_id);
                if (! $res->json('success')) {
                    return;
                }
                $d = (array) $res->json('data');
                $status = (int) ($d['delivered'] ?? 0) > 0 ? 'delivered' : ((int) ($d['failed'] ?? 0) > 0 ? 'failed' : $log->status);
                $log->forceFill(['status' => $status, 'delivered_at' => $status === 'delivered' ? ($log->delivered_at ?? $log->accepted_at ?? $log->triggered_at) : $log->delivered_at,
                    'meta' => array_merge($log->meta ?? [], ['cost_cents' => (int) ($d['cost'] ?? 0), 'parts' => (int) ($d['parts'] ?? 1)])])->save();
                if (SmsCost::book($log)) {
                    $booked++;
                    $cents += (int) ($d['cost'] ?? 0);
                }
            });
        $this->info("Booked {$booked} SMS, KES ".number_format($cents / 100, 2).'.');

        return self::SUCCESS;
    }
}
