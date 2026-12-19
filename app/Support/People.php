<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Shared vocabulary for people: lanes (users.intent), onboarding status pills, and sign-up counts
 * used by the dashboard, User management and Reports.
 */
class People
{
    public const LANES = [
        'individual' => 'Personal',
        'merchant' => 'Merchant',
        'business' => 'Business',
        'techie' => 'Developer',
    ];

    public const STATUS = [
        'waiting_list' => ['Waiting list', 'warning'],
        'invited' => ['Invited', 'info'],
        'in_progress' => ['Onboarding', 'info'],
        'active' => ['Active', 'success'],
    ];

    public static function status(?string $status): array
    {
        [$label, $tone] = self::STATUS[$status] ?? [ucfirst(str_replace('_', ' ', (string) $status)) ?: 'Unknown', 'neutral'];

        return Table::pill($label, $tone);
    }

    public static function lane(?string $intent): string
    {
        return self::LANES[$intent] ?? 'Not chosen';
    }

    /** Sign-ups this month vs last month (for stat deltas), optionally for one lane. */
    public static function growth(?string $lane = null): array
    {
        $q = fn () => User::query()->when($lane, fn ($q) => $q->where('intent', $lane));
        $now = $q()->where('created_at', '>=', now()->startOfMonth())->count();
        $before = $q()->whereBetween('created_at', [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()])->count();

        return [$now, Table::delta($now, $before)];
    }

    /** The day people see: sign-ups are counted per day in Nairobi, not per server (UTC) day. */
    public const TZ = 'Africa/Nairobi';

    /**
     * Daily sign-ups for the last $days days: [labels, counts]. $lane: one lane, 'none' for people who haven't chosen
     * one yet (undecided or empty: most new sign-ups), null for everyone.
     */
    public static function signupSeries(int $days = 30, ?string $lane = null): array
    {
        $today = now(self::TZ)->startOfDay();
        $from = $today->copy()->subDays($days - 1);
        $byDay = User::query()
            ->when($lane === 'none', fn ($q) => $q->where(fn ($w) => $w->whereNull('intent')->orWhereNotIn('intent', array_keys(self::LANES))))
            ->when($lane && $lane !== 'none', fn ($q) => $q->where('intent', $lane))
            ->where('created_at', '>=', $from->copy()->utc())
            ->pluck('created_at')
            ->countBy(fn ($at) => $at->copy()->timezone(self::TZ)->toDateString());

        $labels = $counts = [];
        foreach (range($days - 1, 0) as $ago) {
            $d = $today->copy()->subDays($ago);
            $labels[] = $d->format('j M');
            $counts[] = (int) ($byDay[$d->toDateString()] ?? 0);
        }

        return [$labels, $counts];
    }
}
