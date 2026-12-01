<?php

namespace App\Integrations\Cloud9;

use App\Integrations\RailResult;
use App\Models\RailRequest;
use App\Ramp\RampOrders;
use App\Services\Integrations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where Cloud9 posts PAYIN and PAYOUT webhooks (no session, no CSRF). Believed only when X-Cloud9-Callback-Secret
 * matches the event's secret in the Cloud9 integration; then the payment is read again from Cloud9 by its id before
 * anything is booked. RampOrders::apply() is idempotent, so Cloud9's retries and resends post once.
 */
class Cloud9CallbackController
{
    public function __invoke(Request $request, RampOrders $orders, Cloud9Rail $rail, \App\Ramp\MoneyIn $in): JsonResponse
    {
        $event = strtoupper((string) $request->input('event_type'));
        $c = (array) Integrations::credentials('cloud9');
        $secret = match ($event) {
            'PAYIN' => $c['payin_secret'] ?? null,
            'PAYOUT' => $c['payout_secret'] ?? null,
            'CHARGEBACK' => $c['chargeback_secret'] ?? null,
            default => null,
        };
        if (blank($secret) || ! hash_equals((string) $secret, (string) $request->header('X-Cloud9-Callback-Secret'))) {
            // Enough to see why, never a secret: which of our secrets (if any) the header matches, and the body's shape
            $sent = (string) $request->header('X-Cloud9-Callback-Secret');
            \Illuminate\Support\Facades\Log::warning('Cloud9 callback refused', [
                'event_type' => mb_substr((string) $request->input('event_type'), 0, 40), 'content_type' => $request->header('Content-Type'),
                'header_sent' => $sent !== '', 'header_matches' => collect(['payin_secret', 'payout_secret', 'chargeback_secret'])
                    ->filter(fn ($k) => filled($c[$k] ?? null) && hash_equals((string) $c[$k], $sent))->values()->all(),
                'keys' => array_slice(array_keys($request->all()), 0, 40), 'ip' => $request->ip(),
            ]);

            return response()->json(['error' => 'Unknown callback.'], 401);
        }
        if ($event === 'CHARGEBACK') {
            return $this->chargeback($request);
        }

        $kind = $event === 'PAYIN' ? 'collect' : 'payout';
        $req = RailRequest::where('rail', 'cloud9')->where('kind', $kind)->where('provider_reference', (string) $request->input('id'))->first();
        // A card top-up is known by its checkout until its deposit exists
        if (! $req && $kind === 'collect' && filled($request->input('checkout_id'))) {
            $req = RailRequest::where('rail', 'cloud9')->where('kind', 'collect')->where('provider_reference', (string) $request->input('checkout_id'))->first();
            if ($req) {
                try {
                    $res = $rail->http()->get('payin/deposits/'.$request->input('id').'/');
                    $result = $res->successful() && ($res->json('checkout_id') === $request->input('checkout_id'))
                        ? Cloud9Rail::cardResult($res->json(), $req) : RailResult::unknown();
                } catch (\Throwable $e) {
                    report($e);
                    $result = RailResult::unknown();
                }
                $meta = $req->meta ?? [];
                $meta['callbacks'] = array_merge($meta['callbacks'] ?? [], [['at' => now()->toIso8601String(), 'body' => $request->all()]]);
                $req->forceFill(['meta' => $meta])->save();
                $result->final() && $orders->apply($req, $result);

                return response()->json(['ok' => true]);
            }
        }
        // Paid to someone's own account number from the M-PESA menu: credit their wallet
        if (! $req && $kind === 'collect' && ($account = $request->input('paybill_account.account'))) {
            $user = \App\Models\User::where('cloud9_account', (int) $account)->first();
            if ($user) {
                try {
                    $res = $rail->http()->get('payin/deposits/'.$request->input('id').'/');
                    $deposit = $res->successful() ? $res->json() : null;
                } catch (\Throwable $e) {
                    report($e);
                    $deposit = null;
                }
                // Only what Cloud9 itself confirms, and only to that same account number
                if ($deposit && (int) ($deposit['paybill_account']['account'] ?? 0) === (int) $account) {
                    $orders->creditPaybill($user, $deposit, Cloud9Rail::result($deposit, 'collect'));
                }

                return response()->json(['ok' => true]);
            }
        }
        if (! $req) {
            // Money in nobody's Sharet payment: a deposit straight to Sharet's own Cloud9 account (e.g. from Sharet's paybill),
            // or to an account number nobody has. Only what Cloud9 itself confirms is registered: booked into Cloud9 and
            // suspense, and queued for staff to place (MoneyIn). Anything else unknown: reconciliation finds it.
            $deposit = null;
            if ($kind === 'collect' && filled($request->input('id'))) {
                try {
                    $res = $rail->http()->get('payin/deposits/'.$request->input('id').'/');
                    $deposit = $res->successful() ? $res->json() : null;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            if ($deposit && strtoupper((string) ($deposit['status'] ?? '')) === 'SUCCESS') {
                $net = (int) round(((float) ($deposit['net_amount'] ?? $deposit['amount'] ?? 0)) * 100);
                $net > 0 && $in->unmatched('cloud9', (string) $deposit['id'], $net, [
                    'receipt' => $deposit['provider_reference'] ?? null,
                    'payer' => trim(($deposit['narration'] ?? '').' '.($deposit['phone_number'] ?? '')),
                    'account_reference' => (string) ($deposit['paybill_account']['account'] ?? $deposit['reference'] ?? ''),
                    'why' => filled($deposit['paybill_account']['account'] ?? null) ? 'Paid to an account number no Sharet account has' : "Paid to Sharet's own Cloud9 account",
                    'raw' => $deposit,
                ]);
            } else {
                report(new \RuntimeException('Cloud9 '.$event.' for an unknown id '.$request->input('id')));
            }

            return response()->json(['ok' => true]);
        }

        $meta = $req->meta ?? [];
        $meta['callbacks'] = array_merge($meta['callbacks'] ?? [], [['at' => now()->toIso8601String(), 'body' => $request->except([])]]);
        $req->forceFill(['meta' => $meta])->save();

        // Read it again from Cloud9 by id; the webhook body only stands in if Cloud9 can't be reached
        try {
            $result = $rail->status($req);
        } catch (\Throwable $e) {
            report($e);
            $result = RailResult::unknown();
        }
        if ($result->status === 'unknown') {
            $result = Cloud9Rail::result($request->all(), $kind);
        }
        if ($result->status === 'succeeded' && $kind === 'collect' && (int) round(((float) $request->input('amount')) * 100) !== $req->amount) {
            $result = RailResult::unknown('Cloud9 reported a different amount: left for reconciliation.');
        }

        try {
            match (true) {
                ! $result->final() => null,
                // Money confirmed after we had given up on it: book it, never drop it
                $req->status === 'failed' && $result->status === 'succeeded' && $kind === 'collect' => $orders->lateCollect($req, $result),
                default => $orders->apply($req, $result),
            };
        } catch (\App\Ledger\LedgerException $e) {
            // Ledger frozen: the payload is kept above; ramp:resolve books it once the ledger reopens
            throw_unless($e->reason === 'ledger_frozen', $e);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * A card payment disputed by the cardholder: Cloud9 has already taken the disputed amount out of the MAIN wallet.
     * Nothing is booked automatically (the customer may already have spent it): the payload is kept on the card top-up
     * and staff get a case to decide, and nightly reconciliation shows the gap on 1160 until they do.
     */
    private function chargeback(Request $request): JsonResponse
    {
        // Cloud9 sends chargeback_id, checkout_id, status (PENDING, REFUNDED, CANCELLED), amount, refund_fee, total_debited, reason
        $checkout = (string) $request->input('checkout_id');
        $req = filled($checkout) ? RailRequest::where('rail', 'cloud9')->where('kind', 'collect')
            ->where(fn ($q) => $q->where('provider_reference', $checkout)->orWhere('meta->checkout_id', $checkout))->first() : null;
        $order = $req ? \App\Models\RampOrder::where('collect_request_id', $req->id)->first() : null;
        if ($req) {
            $meta = $req->meta ?? [];
            $meta['chargebacks'] = array_merge($meta['chargebacks'] ?? [], [['at' => now()->toIso8601String(), 'body' => $request->all()]]);
            $req->forceFill(['meta' => $meta])->save();
        }
        $taken = $request->input('total_debited') ?? $request->input('amount');
        if ($order && strtoupper((string) $request->input('status')) !== 'CANCELLED') {
            \App\Models\SupportCase::raise($order, 'CARD_CHARGEBACK', 'The card payment for '.$order->sharetReference().' was disputed'
                .(filled($request->input('reason')) ? ' ('.\Illuminate\Support\Str::limit((string) $request->input('reason'), 80).')' : '')
                .($taken !== null ? '; the payment partner took KES '.$taken : '').'. Decide: recover it from the wallet, or write it off.');
        } else {
            report(new \RuntimeException('Cloud9 CHARGEBACK for an unknown payment: '.json_encode($request->all())));
        }

        return response()->json(['ok' => true]);
    }
}
