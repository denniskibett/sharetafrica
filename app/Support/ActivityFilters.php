<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Activity filters (v2.32), the same on the web list and the app: ?tag=personal|business, ?for=<company id> (one of their businesses), ?category=Rent, ?from=&to=
 * (Nairobi dates). Business means payments tagged Business (or, for older payments, saved to a Business payee);
 * Personal is everything else, money in included.
 */
final class ActivityFilters
{
    public static function apply(Builder $q, Request $request, User $me): Builder
    {
        $tz = 'Africa/Nairobi';
        if ($tag = $request->query('tag')) {
            $business = self::businessPayeeKeys($me);
            $isBusiness = fn ($q) => $q->where('user_id', $me->id)->where(fn ($q) => $q->where('tag', 'business')
                ->orWhere(fn ($q) => $q->whereNull('tag')->where(fn ($q) => self::viaPayee($q, $business, $me))));
            $tag === 'business' ? $q->where($isBusiness) : ($tag === 'personal' ? $q->whereNot($isBusiness) : null);
        }
        if ($request->filled('for') && $request->query('for') !== 'personal') {   // one business (v2.33): only ones the person belongs to
            $company = Payees::resolveFor($me, $request->query('for'))['for_company_id'];
            $keys = \App\Models\Payee::where('user_id', $me->id)->where('for_company_id', $company)->get(['type', 'dest_key'])->map(fn ($p) => $p->type.':'.$p->dest_key)->all();
            $q->where('user_id', $me->id)->where(fn ($q) => $q->where('for_company_id', $company)
                ->orWhere(fn ($q) => $q->whereNull('tag')->whereIn('id', $keys ? self::idsForKeys($me, $keys) : [])));
        }
        if ($cat = $request->query('category')) {
            $q->where('user_id', $me->id)->where(fn ($q) => $q->where('category', $cat)
                ->orWhere(fn ($q) => $q->whereNull('category')->whereIn('id', self::idsByPayeeCategory($me, (string) $cat))));
        }
        $request->filled('from') && $q->where('created_at', '>=', Carbon::parse($request->query('from'), $tz)->startOfDay()->utc());
        $request->filled('to') && $q->where('created_at', '<=', Carbon::parse($request->query('to'), $tz)->endOfDay()->utc());

        return $q;
    }

    /** Older payments (no tag of their own): business when the person's lane or saved payee says so. */
    private static function viaPayee($q, array $keys, User $me): void
    {
        if (Payees::defaultTag($me) === 'business') {
            $q->whereRaw('1 = 1');   // business-lane people: untagged payments were Business, unless a saved payee says Personal (rare; their own tag wins from v2.32)

            return;
        }
        $keys ? $q->whereIn('id', self::idsForKeys($me, $keys)) : $q->whereRaw('1 = 0');
    }

    private static function businessPayeeKeys(User $me): array
    {
        return \App\Models\Payee::where('user_id', $me->id)->where('tag', 'business')->get(['type', 'dest_key'])->map(fn ($p) => $p->type.':'.$p->dest_key)->all();
    }

    private static function idsForKeys(User $me, array $keys): array
    {
        return \App\Models\RampOrder::where('user_id', $me->id)->whereNull('tag')->whereIn('destination_type', Payees::TYPES)->latest('id')->limit(2000)->get(['id', 'destination_type', 'destination'])
            ->filter(fn ($o) => in_array($o->destination_type.':'.Payees::key($o->destination_type, (array) $o->destination), $keys, true))->pluck('id')->all();
    }

    private static function idsByPayeeCategory(User $me, string $cat): array
    {
        $keys = \App\Models\Payee::where('user_id', $me->id)->where('category', $cat)->get(['type', 'dest_key'])->map(fn ($p) => $p->type.':'.$p->dest_key)->all();

        return $keys ? self::idsForKeys($me, $keys) : [];
    }
}
