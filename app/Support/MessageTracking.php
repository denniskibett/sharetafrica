<?php

namespace App\Support;

use App\Integrations\Sms\KenyaSms;
use App\Models\MessageLog;
use App\Models\RampOrder;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Http;

/**
 * Every SMS and email: when it was triggered, when the provider accepted it, and when it reached the recipient.
 * SMS: KenyaSMS has no delivery callback, so `messages:track` asks GET /sms/status/{message_id} until it is delivered,
 * failed or expired. Email: the mail service gives each message a queue id; this server's mail log ties it to the
 * Message-ID (the spam filter re-queues it under a new id with the same Message-ID) and records when the recipient's
 * mail server (Gmail…) accepted it. Tracking never stops a message: every step here swallows its own errors.
 */
final class MessageTracking
{
    public const FINAL = ['delivered', 'failed', 'expired'];

    public static function smsTriggered(string $phone, string $text, ?string $key): ?MessageLog
    {
        try {
            $uuid = $key && preg_match('/^sms:([0-9a-f-]{36}):/', $key, $m) ? $m[1] : null;

            return MessageLog::create(['channel' => 'sms', 'to' => $phone, 'kind' => $key ? mb_substr($key, 0, 64) : null,
                'preview' => mb_substr(str_replace("\n", ' | ', $text), 0, 191), 'ramp_order_id' => $uuid ? RampOrder::where('uuid', $uuid)->value('id') : null,
                'triggered_at' => now(), 'meta' => ['length' => mb_strlen($text), 'parts' => (int) ceil(mb_strlen($text) / 153) ?: 1]
                    // the full text, only until it is delivered or failed: a failed SMS goes by email (SmsFallback). Never a sign-in code.
                    + ($key && str_starts_with($key, '2fa:') ? [] : ['text' => $text])]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @param array{ok: bool, id: ?string, error: ?string} $result */
    public static function smsAccepted(?MessageLog $log, array $result): void
    {
        if (! $log) {
            return;
        }
        try {
            $log->forceFill($result['ok']
                ? ['status' => 'accepted', 'accepted_at' => now(), 'provider_id' => $result['id']]
                : ['status' => 'failed', 'error' => mb_substr((string) $result['error'], 0, 255)])->save();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Mail is about to go: log it and tag it so the "sent" event finds the same row. */
    public static function emailSending(MessageSending $event): void
    {
        try {
            $m = $event->message;
            $to = collect($m->getTo())->map(fn ($a) => $a->getAddress())->implode(', ');
            $log = MessageLog::create(['channel' => 'email', 'to' => mb_substr($to, 0, 191), 'kind' => mb_substr((string) $m->getSubject(), 0, 64),
                'preview' => mb_substr((string) $m->getSubject(), 0, 191), 'triggered_at' => now(),
                'ramp_order_id' => preg_match('/^pay-([0-9a-f-]{36})-/', (string) $m->getHeaders()->get('Message-ID')?->getBodyAsString(), $x)
                    ? RampOrder::where('uuid', $x[1])->value('id') : null]);
            $m->getHeaders()->addTextHeader('X-Sharet-Message', (string) $log->id);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The mail service took it: its queue id is how the mail log will show it being delivered. */
    public static function emailSent(MessageSent $event): void
    {
        try {
            $id = (int) $event->message->getHeaders()->get('X-Sharet-Message')?->getBodyAsString();
            $id && MessageLog::whereKey($id)->update(['status' => 'accepted', 'accepted_at' => now(), 'provider_id' => mb_substr((string) $event->sent->getMessageId(), 0, 191)]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Ask KenyaSMS about every SMS it took but hasn't delivered yet (up to 2 days). Returns how many changed. */
    public static function checkSms(): int
    {
        [$url, $key] = KenyaSms::settings();
        if (! $key) {
            return 0;
        }
        $changed = 0;
        MessageLog::where('channel', 'sms')->where('status', 'accepted')->whereNotNull('provider_id')->where('triggered_at', '>', now()->subDays(2))
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subMinutes(2)))->limit(200)->get()
            ->each(function (MessageLog $log) use ($url, $key, &$changed) {
                try {
                    $res = Http::timeout(10)->acceptJson()->withToken($key)->get($url.'/sms/status/'.$log->provider_id);
                    $status = strtolower((string) ($res->json('data.status') ?? $res->json('status')));
                    // KenyaSMS answers "completed" with counts (delivered / failed), not "delivered" (fixed 15 Dec: none was ever marked delivered)
                    if (in_array($status, ['completed', 'sent', 'done'], true)) {
                        $status = (int) $res->json('data.delivered') > 0 ? 'delivered' : ((int) $res->json('data.failed') > 0 ? 'failed' : 'accepted');
                    }
                    $at = $res->json('data.delivered_at') ?? $res->json('data.updated_at');
                    $update = ['checks' => $log->checks + 1, 'last_checked_at' => now()];
                    if ($res->json('data.cost') !== null) {   // what KenyaSMS charged, in cents: booked as an expense (SmsCost)
                        $update['meta'] = array_merge($log->meta ?? [], ['cost_cents' => (int) $res->json('data.cost'), 'parts' => (int) ($res->json('data.parts') ?: ($log->meta['parts'] ?? 1))]);
                    }
                    if ($status === 'delivered') {
                        $update += ['status' => 'delivered', 'delivered_at' => $at ? \Carbon\Carbon::parse($at) : now()];
                    } elseif (in_array($status, ['failed', 'expired', 'cancelled'], true)) {
                        $update += ['status' => $status === 'cancelled' ? 'failed' : $status, 'error' => mb_substr((string) ($res->json('data.error') ?? $res->json('data.reason') ?? 'KenyaSMS: '.$status), 0, 255)];
                    }
                    $log->forceFill($update)->save();
                    isset($update['status']) && $changed++;
                    if (in_array($log->status, self::FINAL, true)) {
                        SmsCost::book($log);
                        $log->status === 'delivered' && $log->forceFill(['meta' => array_merge($log->meta ?? [], ['text' => null])])->save();
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return $changed;
    }

    /**
     * SMS refused or undelivered (2 min – 2 days ago) go by email (SmsFallback). Run after the send, not during it, so the
     * receipt or reminder email that follows the SMS is already logged and nobody gets the same news twice.
     */
    public static function fallbackFailedSms(): int
    {
        $sent = 0;
        MessageLog::where('channel', 'sms')->whereIn('status', ['failed', 'expired'])
            ->whereBetween('triggered_at', [now()->subDays(2), now()->subMinutes(2)])->latest('id')->limit(200)->get()
            ->filter(fn (MessageLog $log) => ! empty($log->meta['text']) && empty($log->meta['email_fallback']))
            ->each(function (MessageLog $log) use (&$sent) {
                SmsFallback::email($log) && $sent++;
            });

        return $sent;
    }

    /** Read the mail log for emails the mail service took: when the recipient's server accepted them, or bounced them. */
    public static function checkEmail(?string $path = null): int
    {
        $path ??= config('mail.log_path', '/var/log/mail.log');
        $pending = MessageLog::where('channel', 'email')->where('status', 'accepted')->whereNotNull('provider_id')->where('triggered_at', '>', now()->subDays(2))->get();
        if ($pending->isEmpty() || ! is_readable($path)) {
            return 0;
        }
        // The last 8 MB is days of mail on this server
        $fh = fopen($path, 'r');
        fseek($fh, max(0, filesize($path) - 8_000_000));
        $midOf = [];       // queue id → Message-ID
        $queuesOf = [];    // Message-ID → [queue ids]
        $outcome = [];     // queue id → [status, time, detail]
        while (($line = fgets($fh)) !== false) {
            if (preg_match('/^(\w{3}\s+\d+ [\d:]{8}) \S+ postfix\/cleanup\[\d+\]: ([0-9A-F]+): message-id=<([^>]+)>/', $line, $m)) {
                $midOf[$m[2]] = $m[3];
                $queuesOf[$m[3]][] = $m[2];
            } elseif (preg_match('/^(\w{3}\s+\d+ [\d:]{8}) \S+ postfix\/(?:smtp|lmtp)\[\d+\]: ([0-9A-F]+): to=<[^>]+>, relay=(\S+?),.* status=(sent|bounced|deferred) \((.*)\)/', $line, $m)) {
                if (! str_starts_with($m[3], 'spamassassin') && ! str_contains($m[3], 'dovecot')) {
                    $outcome[$m[2]] = [$m[4], $m[1], $m[3].' '.mb_substr($m[5], 0, 120)];
                }
            }
        }
        fclose($fh);
        $changed = 0;
        foreach ($pending as $log) {
            $mid = $midOf[$log->provider_id] ?? null;
            foreach ($mid ? ($queuesOf[$mid] ?? []) : [$log->provider_id] as $q) {
                [$status, $time, $detail] = $outcome[$q] ?? [null, null, null];
                if (! $status || $status === 'deferred') {
                    continue;
                }
                $at = \Carbon\Carbon::createFromFormat('M j H:i:s Y', preg_replace('/\s+/', ' ', $time).' '.now()->year, config('app.timezone'));
                $log->forceFill($status === 'sent'
                    ? ['status' => 'delivered', 'delivered_at' => $at, 'meta' => array_merge($log->meta ?? [], ['relay' => $detail])]
                    : ['status' => 'failed', 'error' => mb_substr('Bounced: '.$detail, 0, 255)])->save();
                $changed++;
                break;
            }
        }

        return $changed;
    }
}
