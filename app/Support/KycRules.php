<?php

namespace App\Support;

use App\Models\Company;
use App\Models\System;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Proper KYC for every account (you decided, 8 Dec):
 *  - Staff are verified like customers (super admins and sys admins excepted). Until config kyc.staff_from they see a reminder; from then a staff member who
 *    is not verified can only reach their own verification and the review queue (so the queue never stops).
 *  - A case waiting for staff more than kyc.overdue_hours (people, businesses, sandbox requests) alerts staff by email
 *    once a day until someone decides it, and shows on Verifications.
 *  - Unverified people who can verify (invited, in progress or active) get up to three reminders, two then four days
 *    apart, by SMS and email. Off until a sys admin switches them on after reading the wording (System kyc.reminders).
 *  - Every person has a role from their onboarding state (users:fix-roles).
 */
final class KycRules
{
    public const STAFF_ROLES = ['support', 'operations', 'admin', 'super_admin', 'techie'];

    /** Staff roles that never need verifying. */
    public const EXEMPT = ['super_admin', 'admin'];

    /** Reminder n (1-based) is sent this many days after the previous one (the first: as soon as they qualify). */
    public const REMINDER_GAPS = [0, 2, 4];

    // ---------------------------------------------------------------- staff

    public static function isStaff(?User $user): bool
    {
        return $user && ! $user->is_business_wallet && $user->hasAnyRole(self::STAFF_ROLES);
    }

    public static function verified(?User $user): bool
    {
        return in_array($user?->kyc_level, ['basic', 'standard'], true);
    }

    /** null: nothing to say · 'due': reminder (grace) · 'locked': staff pages closed until verified. */
    public static function staffState(?User $user): ?string
    {
        // Super admins and sys admins (admin) need no verification (you decided, 8 Dec)
        if (! self::isStaff($user) || self::verified($user) || $user->hasAnyRole(self::EXEMPT)) {
            return null;
        }

        return now()->lt(Carbon::parse(config('kyc.staff_from'), 'Africa/Nairobi')) ? 'due' : 'locked';
    }

    // ---------------------------------------------------------------- waiting for staff

    /** When this person sent their verification (what staff are waiting on), never the last time the row changed. */
    public static function submittedAt(User $u): ?Carbon
    {
        $at = Kyc::data($u)['review']['at'] ?? null;

        return $at ? Carbon::parse($at) : ($u->kyc_submitted_at ? Carbon::parse($u->kyc_submitted_at) : $u->updated_at);
    }

    /** "4 days", "3 weeks": how long something has waited, the one wording for every staff page. */
    public static function waited(?Carbon $since): string
    {
        return $since ? $since->diffForHumans(now(), \Carbon\CarbonInterface::DIFF_ABSOLUTE, false, 1) : '';
    }

    /**
     * Cases waiting for staff longer than the deadline: [['kind', 'name', 'since' (Carbon), 'url'], …], oldest first.
     */
    public static function overdue(?int $hours = null): Collection
    {
        $cut = now()->subHours($hours ?? (int) config('kyc.overdue_hours'));
        $people = User::where('kyc_review', 'pending')->get()->map(function (User $u) {
            return ['kind' => 'Personal verification', 'id' => 'u'.$u->id, 'name' => $u->name, 'since' => self::submittedAt($u),
                'url' => route('users.show', $u).'#verification'];
        });
        $businesses = Company::whereNull('verified_at')->get()->flatMap(function (Company $c) {
            $out = [];
            $review = $c->settings['kyb_review']['status'] ?? null;
            $progress = \App\Http\Controllers\CompanySettingsController::progressOf($c);
            if ($review !== 'rejected' && $progress['done'] >= $progress['of']) {
                $out[] = ['kind' => 'Business verification', 'id' => 'c'.$c->id, 'name' => $c->name,
                    'since' => Carbon::parse($c->settings['kyb_updated_at'] ?? $c->updated_at), 'url' => route('admin.businesses.index')];
            }

            return $out;
        });
        $sandbox = Company::all()->filter(fn (Company $c) => \App\Sandbox\Sandbox::status($c) === 'requested')->map(fn (Company $c) => [
            'kind' => 'Sandbox request', 'id' => 's'.$c->id, 'name' => $c->name,
            'since' => Carbon::parse($c->settings['sandbox']['requested_at'] ?? $c->updated_at), 'url' => route('admin.businesses.index'),
        ]);

        return $people->concat($businesses)->concat($sandbox)->filter(fn ($x) => $x['since']->lt($cut))->sortBy('since')->values();
    }

    /** Email staff who review (admin.users) about overdue cases, once a day per case. Returns how many cases were in the email. */
    public static function alertOverdue(): int
    {
        $cases = self::overdue()->reject(fn ($c) => cache()->has('kyc-overdue:'.$c['id'].':'.now('Africa/Nairobi')->toDateString()))->values();
        if ($cases->isEmpty()) {
            return 0;
        }
        $staff = User::permission('admin.users')->where('is_business_wallet', false)->whereNotNull('email')->get();
        $details = $cases->mapWithKeys(fn ($c) => [$c['kind'].': '.$c['name'] => 'waiting '.$c['since']->diffForHumans(null, true)])->all();
        foreach ($staff as $s) {
            \Illuminate\Support\Facades\Mail::to($s->email)->send(new \App\Mail\SharetMail(
                $cases->count() === 1 ? '1 verification is waiting for you' : $cases->count().' verifications are waiting for you',
                ['eyebrow' => 'Sharet staff', 'heading' => 'Waiting over '.config('kyc.overdue_hours').' hours',
                    'lines' => ['These people and businesses are waiting for a staff decision. Please approve or reject them today.'],
                    'button' => ['label' => 'Open Verifications', 'url' => route('admin.verifications.index')], 'details' => $details, 'detailsTitle' => 'Waiting']));
        }
        $cases->each(fn ($c) => cache()->put('kyc-overdue:'.$c['id'].':'.now('Africa/Nairobi')->toDateString(), true, now()->addDay()));
        \Illuminate\Support\Facades\Log::warning('KYC cases waiting for staff', ['cases' => $cases->pluck('id')->all(), 'staff' => $staff->count()]);

        return $cases->count();
    }

    // ---------------------------------------------------------------- reminders

    public static function remindersOn(): bool
    {
        return (bool) System::settings()->setting('kyc.reminders', false);
    }

    /** People who should verify and haven't, and can (not waiting list, not waiting for staff, no test or system accounts). */
    public static function unverified(): Collection
    {
        return User::whereIn('onboarding_status', ['invited', 'in_progress', 'active'])
            ->where(fn ($q) => $q->whereNull('kyc_level')->orWhere('kyc_level', 'none'))
            ->where(fn ($q) => $q->whereNull('kyc_review')->orWhere('kyc_review', 'rejected'))
            ->where('is_business_wallet', false)->whereNull('frozen_at')
            ->where('email', 'not like', '%@example.%')->where('email', 'not like', '%.test')->where('email', 'not like', '%@sandbox.sharet.africa')
            ->get();
    }

    /** The reminder this person is due now (1..3), or null. */
    public static function dueReminder(User $user): ?int
    {
        $sent = (array) ($user->kyc_reminders ?? []);
        $n = count($sent) + 1;
        if ($n > count(self::REMINDER_GAPS)) {
            return null;
        }
        $last = $sent ? Carbon::parse(end($sent)) : null;

        return ! $last || $last->lte(now()->subDays(self::REMINDER_GAPS[$n - 1])) ? $n : null;
    }

    /** [sms, email subject, email lines] for reminder $n. The wording staff approve on Verifications. */
    public static function wording(User $user, int $n): array
    {
        $first = SmsText::firstName($user) ?: 'Hi';
        $link = route('profile.edit').'#verification';
        $sms = match ($n) {
            1 => "$first, finish setting up Sharet: verify with your ID and a selfie. It takes about 3 minutes, then you can send and receive money. $link",
            2 => "$first, your Sharet account is waiting. Verify with your ID and a selfie to start sending money for less. $link",
            default => "$first, last reminder: verify your Sharet account with your ID and a selfie to unlock payments. $link",
        };
        $subject = $n === 3 ? 'Last reminder: verify your Sharet account' : 'Finish verifying your Sharet account';
        $lines = [
            'You are one step from using Sharet: verify your account with your ID (front and back) and three quick selfies.',
            'It takes about 3 minutes. Once you are verified you can send, receive and withdraw money.',
            'We ask everyone for this because Sharet moves real money: it keeps your account safe and is required by law.',
        ];

        return [$sms, $subject, $lines, $link];
    }

    /** Send every reminder due now (only when switched on). Returns how many people were reminded. */
    public static function sendReminders(bool $force = false): int
    {
        if (! $force && ! self::remindersOn()) {
            return 0;
        }
        $count = 0;
        foreach (self::unverified() as $user) {
            if (! ($n = self::dueReminder($user))) {
                continue;
            }
            [$sms, $subject, $lines, $link] = self::wording($user, $n);
            if ($phone = \App\Integrations\Sms\Sms::msisdn((string) $user->phone)) {
                \App\Integrations\Sms\Sms::send($phone, $sms, 'kyc-remind:'.$user->id.':'.$n);
            }
            if ($user->email && $user->hasVerifiedEmail()) {
                rescue(fn () => \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\SharetMail($subject,
                    ['eyebrow' => 'Sharet', 'heading' => 'Verify your account', 'lines' => $lines, 'button' => ['label' => 'Verify now', 'url' => $link]])));
            }
            $user->forceFill(['kyc_reminders' => array_merge((array) ($user->kyc_reminders ?? []), [now()->toIso8601String()])])->saveQuietly();
            $count++;
        }

        return $count;
    }
}
