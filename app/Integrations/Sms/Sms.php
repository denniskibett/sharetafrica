<?php

namespace App\Integrations\Sms;

/**
 * The one way Sharet sends an SMS: KenyaSMS on the SHARETENT account, sender SHARETENT. There is no other provider and
 * no fallback: a send that fails stays failed (reported to the log).
 */
class Sms
{
    /** $phone 2547…; $key makes a retry send once. True when KenyaSMS accepted it. */
    public static function send(string $phone, string $message, ?string $key = null): bool
    {
        $text = \App\Support\SmsText::plain($message);   // standard SMS characters only: one 160-character part, not Unicode
        if (\App\Sandbox\Sandbox::active()) {   // the business sandbox never texts anyone
            return true;
        }
        $log = \App\Support\MessageTracking::smsTriggered($phone, $text, $key);
        $r = KenyaSms::sendDetailed($phone, $text, $key);
        \App\Support\MessageTracking::smsAccepted($log, $r);

        return $r['ok'];
    }

    /** Integrations › KenyaSMS › Send test SMS: always to config('sms.test_to'), never to a customer. */
    public static function test(): array
    {
        $to = self::msisdn((string) config('sms.test_to'));
        if (! $to) {
            return [false, 'SMS_TEST_TO is not a Kenyan mobile number.'];
        }
        $ok = self::send($to, \App\Support\SmsText::lines(['Hi from Sharet! This is a test message: your SMS are working.', 'Sent '.now('Africa/Nairobi')->format('H:i, j M Y').'.', 'Enjoy Sharet!']), 'sms-test:'.now()->timestamp);

        return [$ok, $ok ? 'Test SMS sent to 0'.substr($to, 3).'.' : 'KenyaSMS did not accept the test SMS. Check the key (KENYASMS_KEY or this card) and that SMS_DRIVER=kenyasms.'];
    }

    /** 2547…/2541… from 07…, 01…, +254…, or null. */
    public static function msisdn(string $phone): ?string
    {
        $d = preg_replace('/\D/', '', $phone);
        $d = preg_replace('/^0(?=[17]\d{8}$)/', '254', $d);

        return preg_match('/^254[17]\d{8}$/', $d) ? $d : null;
    }
}
