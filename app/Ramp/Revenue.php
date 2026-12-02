<?php

namespace App\Ramp;

use App\Models\RailRequest;
use App\Models\RampOrder;
use App\Ramp\Markup;

/**
 * Who kept what on one payment: what the partner kept (Cloud9's charge, or Safaricom's band on the paybill) and what
 * Sharet kept (its markup and fee, after excise), by the rail the money left on. One place, so Revenue share and the
 * referral cashback (50% of what Sharet kept) always agree.
 */
final class Revenue
{
    /** @return array{rail: string, moved: int, partner: int, estimated: bool, sharet: int, excise: int} */
    public static function split(RampOrder $o, ?RailRequest $collect = null, ?RailRequest $payout = null): array
    {
        $collect ??= $o->collect_request_id ? RailRequest::find($o->collect_request_id) : null;
        $payout ??= $o->payout_request_id ? RailRequest::find($o->payout_request_id) : null;
        $req = $payout ?? $collect;
        $rail = $o->rail === 'internal' ? 'internal' : ($req?->rail ?? $o->rail);
        $reported = (int) ($collect?->meta['charge'] ?? 0) + (int) ($payout?->meta['charge'] ?? 0);
        $estimated = false;
        if (! $reported && $payout && $rail === 'daraja') {
            $bands = config('pricing.safaricom_bands');
            $band = collect($bands)->first(fn ($b) => $o->amount <= $b[0]) ?? end($bands);
            $reported = (int) $band[1];
            $estimated = true;
        }
        if ($o->destination_type === 'wallet') {
            $sharet = max(0, (int) $o->fee - (int) ($collect?->meta['charge'] ?? 0));   // the markup taken from money in (excise inside it)
            $excise = $sharet ? Markup::excise($sharet) : 0;
            $sharet -= $excise;
            $moved = (int) $o->total;
        } else {
            $sharet = (int) $o->fee + (int) $o->rounding - $reported;   // fee less what the partner kept; excise is on top
            $excise = (int) $o->excise;
            $moved = (int) $o->amount;
        }

        return ['rail' => $rail, 'moved' => $moved, 'partner' => $reported, 'estimated' => $estimated, 'sharet' => $sharet, 'excise' => $excise];
    }
}
