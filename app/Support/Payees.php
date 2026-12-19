<?php

namespace App\Support;

use App\Ledger\Money;
use App\Models\Payee;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\Destination;
use Illuminate\Validation\ValidationException;

/**
 * Saved payees (v2.28): a name, a "what for" and Personal/Business for each destination a person pays. Saving never
 * moves money; a paid payment to a saved destination updates its times paid and last amount.
 */
final class Payees
{
    public const TYPES = ['sharet', 'phone', 'paybill', 'till', 'bank'];

    public const CATEGORIES = ['Rent', 'Stock', 'Salary', 'School fees', 'Family', 'Utilities', 'Transport', 'Food', 'Other'];

    /** Paybills people know by name: [name, logo file under public/images, brand colour for initials]. */
    public const KNOWN = [
        '888880' => ['KPLC prepaid', null, '#F5A800'], '888888' => ['KPLC postpaid', null, '#F5A800'],
        '444900' => ['Nairobi Water', null, '#0077C8'], '200999' => ['DStv', null, '#0033A1'], '423655' => ['GOtv', null, '#E30613'],
        '247247' => ['Equity Bank', 'partners/equity.png', '#A32A29'], '522522' => ['KCB Bank', 'partners/kcb.png', '#00A651'],
        '400200' => ['Co-operative Bank', 'partners/coop.png', '#00843D'], '880100' => ['NCBA Bank', null, '#1D1D1B'],
        '542542' => ['I&M Bank', null, '#E30613'], '303030' => ['Absa Bank', null, '#DC0032'], '600100' => ['Stanbic Bank', null, '#0033A1'],
        '222111' => ['Family Bank', null, '#7A1F7F'],
    ];

    /** The same destination always gives the same key (so it is saved once): type + its identifying fields. */
    public static function key(string $type, array $d): string
    {
        $parts = match ($type) {
            'sharet' => [strtolower(ltrim((string) ($d['handle'] ?? ''), '@'))],
            'phone' => [$d['phone'] ?? ''],
            'paybill' => [$d['paybill'] ?? '', strtoupper((string) ($d['account'] ?? ''))],
            'till' => [$d['till'] ?? ''],
            'bank' => [$d['bank'] ?? '', $d['account'] ?? ''],
            default => [],
        };

        return mb_substr(implode('|', $parts), 0, 120);
    }

    /** Checked and normalised like a payment's destination; a @name must be a real Sharet user. */
    public static function normalise(string $type, array $in): array
    {
        if ($type === 'sharet') {
            $u = Handle::find((string) ($in['handle'] ?? ''));
            if (! $u) {
                throw ValidationException::withMessages(['handle' => 'No Sharet account has that @name.']);
            }

            return ['handle' => $u->handle];
        }
        $d = Destination::normalise($type, $in)[0];
        unset($d['via']);

        return $d;
    }

    public static function save(User $user, array $data, ?Payee $payee = null): Payee
    {
        $type = $payee?->type ?? $data['type'];
        $dest = $payee ? $payee->destination : self::normalise($type, (array) ($data['destination'] ?? []));
        // only what was sent changes; an empty category clears it
        $attrs = [];
        isset($data['name']) && $attrs['name'] = trim($data['name']);
        array_key_exists('category', $data) && $attrs['category'] = $data['category'] ?: null;
        isset($data['tag']) && $attrs['tag'] = $data['tag'];
        isset($data['tag']) && $data['tag'] === 'personal' && $attrs['for_company_id'] = null;
        if (array_key_exists('for', $data) || array_key_exists('for_company_id', $data)) {   // "Usually for": Personal or one of their businesses
            $f = self::resolveFor($user, $data['for'] ?? $data['for_company_id'] ?? 'personal');
            $attrs['tag'] = $f['tag'];
            $attrs['for_company_id'] = $f['for_company_id'];
        }
        array_key_exists('pinned', $data) && $attrs['pinned'] = (bool) $data['pinned'];
        if ($payee) {
            $payee->update($attrs);

            return $payee->fresh();
        }
        $key = self::key($type, $dest);
        $p = Payee::firstOrNew(['user_id' => $user->id, 'type' => $type, 'dest_key' => $key]);
        $p->fill(['destination' => $dest] + $attrs + ['name' => self::suggestName($type, $dest), 'tag' => self::defaultTag($user)]);
        if (! $p->exists) {   // what they already paid there counts
            $paid = self::paidTo($user, $type, $dest);
            $p->fill(['times_paid' => $paid->count(), 'last_amount' => $paid->first()?->amount, 'last_paid_at' => $paid->first()?->created_at]);
        }
        $p->save();

        return $p;
    }

    /** Business-lane people tag new payees Business by default. */
    public static function defaultTag(User $user): string
    {
        return in_array($user->intent, ['merchant', 'business'], true) || $user->is_business_wallet ? 'business' : 'personal';
    }

    public static function suggestName(string $type, array $d): string
    {
        return match ($type) {
            'sharet' => '@'.($d['handle'] ?? ''),
            'paybill' => self::KNOWN[$d['paybill'] ?? ''][0] ?? 'Paybill '.($d['paybill'] ?? ''),
            'till' => 'Till '.($d['till'] ?? ''),
            'bank' => config('pricing.banks.'.($d['bank'] ?? '')) ?? 'Bank account',
            default => (function () use ($d) {
                $u = isset($d['phone']) ? User::where('phone', Identity::normalisePhone($d['phone']))->first() : null;

                return $u?->name ?: 'M-PESA '.($d['phone'] ?? '');
            })(),
        };
    }

    /** "Paybill 888880 · 0142…", "0712 345 678", "@grace". */
    public static function subtitle(string $type, array $d): string
    {
        $fmt = fn ($p) => preg_match('/^254(\d{3})(\d{3})(\d{3})$/', (string) $p, $m) ? "0{$m[1]} {$m[2]} {$m[3]}" : (string) $p;

        return match ($type) {
            'sharet' => '@'.($d['handle'] ?? ''),
            'phone' => $fmt($d['phone'] ?? ''),
            'paybill' => 'Paybill '.($d['paybill'] ?? '').(filled($d['account'] ?? null) ? ' · '.mb_strimwidth((string) $d['account'], 0, 10, '…') : ''),
            'till' => 'Till '.($d['till'] ?? ''),
            'bank' => (config('pricing.banks.'.($d['bank'] ?? '')) ?? 'Bank').' · '.mb_substr((string) ($d['account'] ?? ''), -4),
            default => '',
        };
    }

    /** [logo url or null, brand colour or null] for banks and known billers. */
    public static function logo(string $type, array $d): array
    {
        $paybill = $type === 'bank' ? config('pricing.bank_paybills.'.($d['bank'] ?? '')) : ($type === 'paybill' ? ($d['paybill'] ?? null) : null);
        $known = $paybill ? (self::KNOWN[$paybill] ?? null) : null;

        return [$known && $known[1] ? asset('images/'.$known[1]) : null, $known[2] ?? null];
    }

    public static function present(Payee $p): array
    {
        [$logo, $colour] = self::logo($p->type, $p->destination);

        return [
            'id' => $p->id, 'type' => $p->type, 'destination' => $p->destination, 'name' => $p->name,
            'subtitle' => self::subtitle($p->type, $p->destination), 'category' => $p->category, 'tag' => $p->tag, 'for_company_id' => $p->for_company_id, 'for' => self::forLabel($p->user_id, $p->for_company_id), 'pinned' => $p->pinned,
            'logo' => $logo, 'colour' => $colour, 'initials' => self::initials($p->name),
            'last_amount' => $p->last_amount !== null ? Money::format($p->last_amount) : null, 'times_paid' => $p->times_paid,
            'last_paid' => $p->last_paid_at?->timezone('Africa/Nairobi')->format('j M Y'),
        ];
    }

    public static function initials(string $name): string
    {
        $words = preg_split('/[\s@._-]+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);

        return strtoupper(mb_substr($words[0] ?? 'S', 0, 1).mb_substr($words[1] ?? '', 0, 1));
    }

    /** Pinned first, then the most paid, then names. */
    public static function forUser(User $user)
    {
        return Payee::where('user_id', $user->id)->orderByDesc('pinned')->orderByDesc('times_paid')->orderBy('name')->get();
    }

    /** A payment that went through to a saved destination counts toward it. */
    public static function recordPaid(RampOrder $o): void
    {
        if ($o->status !== 'paid' || ! in_array($o->destination_type, self::TYPES, true) || ! $o->user_id) {
            return;
        }
        $dest = (array) $o->destination;
        Payee::where('user_id', $o->user_id)->where('type', $o->destination_type)->where('dest_key', self::key($o->destination_type, $dest))
            ->get()->each(fn (Payee $p) => $p->forceFill(['times_paid' => $p->times_paid + 1, 'last_amount' => $o->amount, 'last_paid_at' => $o->updated_at ?? now()])->save());
    }

    /** Paid payments to this destination, newest first. */
    public static function paidTo(User $user, string $type, array $d)
    {
        $key = self::key($type, $d);

        return RampOrder::where('user_id', $user->id)->where('destination_type', $type)->where('status', 'paid')->latest('id')->limit(500)->get()
            ->filter(fn ($o) => self::key($type, (array) $o->destination) === $key)->values();
    }

    /**
     * "Personal" or a business id from the app/web: ['tag' => personal|business, 'for_company_id' => ?int]. A business
     * must be one the person belongs to (any role): 403 otherwise; anything else is 422.
     */
    public static function resolveFor(User $user, string|int|null $for): array
    {
        if ($for === null || $for === '' || $for === 'personal' || $for === 0 || $for === '0') {
            return ['tag' => 'personal', 'for_company_id' => null];
        }
        if (! is_numeric($for)) {
            throw ValidationException::withMessages(['for' => 'Choose Personal or one of your businesses.']);
        }
        abort_unless(\App\Business\Businesses::memberships($user)->contains('company_id', (int) $for), 403, 'That is not one of your businesses.');

        return ['tag' => 'business', 'for_company_id' => (int) $for];
    }

    /** {id, name} of a business the person still belongs to, else null. */
    public static function forLabel(int $userId, ?int $companyId): ?array
    {
        if (! $companyId) {
            return null;
        }
        $name = \App\Models\BusinessMember::where('user_id', $userId)->where('company_id', $companyId)->with('company')->first()?->company?->name;

        return $name ? ['id' => $companyId, 'name' => $name] : null;
    }

    /**
     * Personal/Business (and which business) and what for, for a new outgoing payment (v2.32, v2.33). What the person
     * chose wins ($for, else $tag); then the saved payee; then what they chose last time for this destination; then
     * their lane's default.
     *
     * @return array{tag: string, category: ?string, for_company_id: ?int}
     */
    public static function tagFor(User $user, string $type, array $dest, ?string $tag = null, ?string $category = null, string|int|null $for = null): array
    {
        $key = self::key($type, \Illuminate\Support\Arr::except($dest, RampOrder::META_KEYS + ['card_part']));
        $payee = $key !== '' ? Payee::where('user_id', $user->id)->where('type', $type)->where('dest_key', $key)->first() : null;
        $chosen = $for !== null ? self::resolveFor($user, $for) : null;
        $last = ($chosen === null && ($tag === null || $category === null)) && ! $payee && $key !== ''
            ? RampOrder::where('user_id', $user->id)->where('destination_type', $type)->whereNotNull('tag')->latest('id')->limit(100)->get()
                ->first(fn ($o) => self::key($type, (array) $o->destination) === $key) : null;
        if ($chosen) {
            $outTag = $chosen['tag'];
            $company = $chosen['for_company_id'];
        } else {
            $outTag = in_array($tag, ['personal', 'business'], true) ? $tag : ($payee?->tag ?? $last?->tag ?? self::defaultTag($user));
            $company = null;
            $source = in_array($tag, ['personal', 'business'], true) ? null : ($payee ?? $last);
            if ($outTag === 'business' && ($c = $source?->for_company_id ?? (in_array($tag, ['personal', 'business'], true) ? $payee?->for_company_id : null))) {
                $company = self::resolveCompanyQuietly($user, (int) $c);
            }
        }

        return ['tag' => $outTag, 'category' => $category !== null ? ($category ?: null) : ($payee?->category ?? $last?->category), 'for_company_id' => $company];
    }

    /** A remembered business only counts while the person still belongs to it. */
    private static function resolveCompanyQuietly(User $user, int $companyId): ?int
    {
        return \App\Business\Businesses::memberships($user)->contains('company_id', $companyId) ? $companyId : null;
    }

    /** The tag a payment counts as: its own, else its saved payee's, else the person's lane default (payments from before v2.32 have none). */
    public static function effective(RampOrder $o, ?array $payeeMap = null): array
    {
        if ($o->tag) {
            return ['tag' => $o->tag, 'category' => $o->category, 'for_company_id' => $o->for_company_id];
        }
        $payee = ($payeeMap ?? [])[$o->destination_type.':'.self::key($o->destination_type, (array) $o->destination)] ?? null;

        return ['tag' => $payee['tag'] ?? ($o->user ? self::defaultTag($o->user) : 'personal'), 'category' => $o->category ?? ($payee['category'] ?? null), 'for_company_id' => $payee['for_company_id'] ?? null];
    }

    /** type:dest_key => [tag, category] for one person's saved payees. */
    public static function map(User $user): array
    {
        return Payee::where('user_id', $user->id)->get(['type', 'dest_key', 'tag', 'category', 'for_company_id'])
            ->mapWithKeys(fn ($p) => [$p->type.':'.$p->dest_key => ['tag' => $p->tag, 'category' => $p->category, 'for_company_id' => $p->for_company_id]])->all();
    }

    /**
     * Re-tag a past payment (Activity). With $always the saved payee for that destination takes the same tag and
     * category (and is created when missing), so the next payment starts that way.
     */
    public static function retag(User $user, RampOrder $o, ?string $tag, ?string $category, bool $always = false, string|int|null $for = null): RampOrder
    {
        abort_unless($o->user_id === $user->id && in_array($o->destination_type, self::TYPES, true), 404);
        $attrs = [];
        if ($for !== null) {   // Personal or one of their businesses
            $f = self::resolveFor($user, $for);
            $tag = $f['tag'];
            $attrs['for_company_id'] = $f['for_company_id'];
        } elseif ($tag === 'personal') {
            $attrs['for_company_id'] = null;
        }
        $tag !== null && $attrs['tag'] = $tag;
        $category !== null && $attrs['category'] = $category ?: null;
        $o->forceFill($attrs)->save();
        if ($always) {
            $dest = \Illuminate\Support\Arr::except((array) $o->destination, RampOrder::META_KEYS + ['card_part']);
            $payee = self::save($user, ['type' => $o->destination_type, 'destination' => $dest] + $attrs);
            $payee->forceFill($attrs)->save();
        }

        return $o->fresh();
    }

    /** One payee with what a person has paid them: totals this month and this year, the history, and any schedules. */
    public static function detail(User $user, Payee $p): array
    {
        $paid = self::paidTo($user, $p->type, $p->destination);
        $month = now('Africa/Nairobi')->startOfMonth();
        $year = now('Africa/Nairobi')->startOfYear();
        $sum = fn ($from) => (int) $paid->filter(fn ($o) => $o->created_at->gte($from->copy()->utc()))->sum('amount');

        return self::present($p) + [
            'month_total' => Money::format($sum($month)), 'year_total' => Money::format($sum($year)),
            'history' => $paid->take(50)->map(fn ($o) => ['uuid' => $o->uuid, 'date' => $o->created_at->timezone('Africa/Nairobi')->format('j M Y'),
                'amount' => Money::format($o->amount), 'signed' => '−'.Money::format($o->amount), 'tag' => $o->tag, 'for' => self::forLabel($user->id, $o->for_company_id), 'category' => $o->category, 'url' => route('pay.show', $o->uuid)])->values(),
            'schedules' => \App\Models\ScheduledPayment::where('payee_id', $p->id)->whereIn('status', ['active', 'paused'])->get()
                ->map(fn ($s) => \App\Schedules\Schedules::present($s))->values(),
        ];
    }
}
