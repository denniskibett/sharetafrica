<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Integrations\Cloud9\Cloud9Rail;
use App\Ledger\Ledger;
use App\Ledger\Money;
use App\Models\RailRequest;
use App\Models\RailRoute;
use App\Models\RailRouteChange;
use App\Models\RampOrder;
use App\Security\Lockdown;
use App\Services\Integrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * System › Payment rails: which partner moves each kind of payment (the M-PESA paybill through Daraja, or Cloud9).
 * Every payment still goes through Sharet: one reference, one ledger. Changing a route takes two people: one proposes
 * with a reason, a different one approves with their password. Both are logged. Payments already moving finish on
 * the rail they started on.
 */
class RailsController extends Controller
{
    public function index(Ledger $ledger)
    {
        $routes = RailRoute::with('approver:id,name')->get()->keyBy('movement');
        $cloud9 = (array) Integrations::credentials('cloud9');

        return view('admin.rails.index', [
            'routes' => $routes,
            'movements' => RailRoute::MOVEMENTS,
            'cloud9Default' => app(\App\Integrations\Rails::class)->cloud9(),
            'backup' => [
                'in' => ['on' => \App\Integrations\Rails::backupOn('in'), 'ready' => \App\Integrations\Rails::paybillReady('collect'), 'last' => \App\Models\System::settings()->setting('rails.backup_in_changed')],
                'out' => ['on' => \App\Integrations\Rails::backupOn('out'), 'ready' => \App\Integrations\Rails::paybillReady('payout'), 'last' => \App\Models\System::settings()->setting('rails.backup_out_changed')],
            ],
            'mixed' => \App\Models\RailOutsideMove::latest('id')->limit(10)->get(),
            'waiting' => \App\Models\UnmatchedDeposit::where('status', 'open')->oldest('id')->limit(50)->get(),
            'c2b' => ['on' => \App\Integrations\Rails::c2bOn(), 'last' => \App\Models\System::settings()->setting('rails.c2b_changed')],
            'rails' => $this->choosable(),
            'pending' => RailRouteChange::with('proposer:id,name')->where('status', 'pending')->latest()->get(),
            'history' => RailRouteChange::with(['proposer:id,name', 'decider:id,name'])->where('status', '!=', 'pending')->latest('decided_at')->limit(10)->get(),
            'balances' => [
                ['M-PESA paybill · working (1110)', $ledger->account('1110')->fresh()->natural()],
                ['M-PESA paybill · utility (1120)', $ledger->account('1120')->fresh()->natural()],
                ['Cloud9 · MAIN KES wallet (1160)', $ledger->account('1160')->fresh()->natural()],
            ],
            'legacy' => ['collect' => config('rails.collect') ?: config('rails.default'), 'payout' => config('rails.payout') ?: config('rails.default')],
            'cloud9' => ['connected' => filled($cloud9['api_key'] ?? null), 'environment' => $cloud9['environment'] ?? 'sandbox',
                'secrets' => ['PAYIN' => filled($cloud9['payin_secret'] ?? null), 'PAYOUT' => filled($cloud9['payout_secret'] ?? null), 'CHARGEBACK' => filled($cloud9['chargeback_secret'] ?? null)]],
            'callbackUrl' => \App\Integrations\Cloud9\Cloud9Rail::callbackUrl(),
            'watch' => \Illuminate\Support\Facades\Cache::get(\App\Console\Commands\Cloud9Watch::CACHE),
            'testList' => config('rails.collect_only_for'),
        ]);
    }

    /** The sys admin switches Sharet's paybill on or off as Cloud9's backup (fresh password, a reason, logged). */
    public function backup(Request $request)
    {
        $data = $request->validate(['direction' => 'required|in:in,out,c2b', 'state' => 'required|in:on,off', 'reason' => 'required|string|min:10|max:300']);
        $key = $data['direction'] === 'c2b' ? 'rails.c2b' : 'rails.backup_'.$data['direction'];
        $system = \App\Models\System::settings();
        $settings = $system->settings ?? [];
        data_set($settings, $key, $data['state'] === 'on');
        data_set($settings, $key.'_changed', ['state' => $data['state'], 'by' => $request->user()->name, 'at' => now()->toIso8601String(), 'reason' => strip_tags($data['reason'])]);
        $system->forceFill(['settings' => $settings])->save();
        Lockdown::log('payment rail switch '.$key.' '.$data['state'], ['reason' => $data['reason']]);
        if ($data['direction'] === 'c2b') {
            return back()->with('status', $data['state'] === 'on'
                ? "Direct payments to Sharet's paybill are credited automatically by their account number. Register the URLs with Safaricom: php artisan mpesa:c2b-register"
                : "Direct payments to Sharet's paybill are paused: each waits for staff to place it.");
        }
        $what = $data['direction'] === 'in' ? 'receiving money' : 'paying out';

        return back()->with('status', $data['state'] === 'on'
            ? "Sharet's paybill backs Cloud9 up for {$what} again."
            : "Sharet's paybill is off for {$what}: if Cloud9 refuses or fails, nothing else does it.");
    }

    /** Staff say whose money it is (fresh password, a reason): a customer's wallet, a move between rails, or owner funds. */
    public function place(Request $request, \App\Models\UnmatchedDeposit $deposit, \App\Ramp\MoneyIn $in)
    {
        $data = $request->validate(['as' => 'required|in:customer,rail_move,owner', 'customer' => 'nullable|string|max:80', 'reason' => 'required|string|min:10|max:300']);
        $customer = $data['as'] === 'customer' ? \App\Ramp\MoneyIn::match($data['customer'] ?? null) : null;
        $in->place($deposit, $data['as'], $customer, strip_tags($data['reason']), $request->user());

        return back()->with('status', \App\Ramp\MoneyIn::label($deposit).' placed: '.\App\Ramp\MoneyIn::PLACE_AS[$data['as']].($customer ? ' ('.$customer->name.')' : '').'.');
    }

    /**
     * Records money Sharet put into its Cloud9 wallet (e.g. sent from the owner's own Cloud9 wallet), so payouts can
     * use it: owner funds 3100 -> 1160, never more than Cloud9 itself holds (ledger:fund), fresh password, logged.
     */
    public function fund(Request $request)
    {
        $data = $request->validate(['amount' => 'required|numeric|min:1|max:100000000', 'note' => 'required|string|max:200']);
        // money on Cloud9 the books don't have may be a customer's (an unbooked payment), never record it as ours unchecked
        $watch = \Illuminate\Support\Facades\Cache::get(\App\Console\Commands\Cloud9Watch::CACHE);
        if (($watch['gap'] ?? 0) > 0 && ! $request->boolean('own_money')) {
            throw ValidationException::withMessages(['own_money' => 'Check that this is Sharet\'s own money, not a customer\'s payment, first.']);
        }
        $code = \Illuminate\Support\Facades\Artisan::call('ledger:fund', ['account' => '1160', 'amount' => (string) $data['amount'],
            '--note' => strip_tags($data['note']).' (recorded by '.$request->user()->name.')', '--by' => $request->user()->id]);
        $out = trim(\Illuminate\Support\Facades\Artisan::output());
        if ($code !== 0) {
            throw ValidationException::withMessages(['amount' => \Illuminate\Support\Str::afterLast($out, "\n") ?: 'Could not record it.']);
        }
        \Illuminate\Support\Facades\Artisan::call('cloud9:watch');

        return back()->with('status', 'Recorded KES '.number_format((float) $data['amount'], 2).' put into Cloud9. Payouts can use it now.');
    }

    /** One person proposes a route change, with a reason. Nothing moves until someone else approves it. */
    public function propose(Request $request)
    {
        $data = $request->validate([
            'movement' => ['required', Rule::in(array_keys(RailRoute::MOVEMENTS))],
            'rail' => ['required', Rule::in(array_keys($this->choosable()))],
            'fallback' => ['nullable', Rule::in(array_keys($this->choosable())), 'different:rail'],
            'audience' => ['required', Rule::in(array_keys(RailRoute::AUDIENCES))],
            'reason' => ['required', 'string', 'max:300'],
        ], ['fallback.different' => 'The fallback must be a different rail.']);
        foreach (array_filter([$data['rail'], $data['fallback'] ?? null]) as $rail) {
            $this->assertReady($rail);
        }
        RailRouteChange::where('movement', $data['movement'])->where('status', 'pending')->update(['status' => 'withdrawn', 'decided_at' => now(), 'decision_note' => 'Replaced by a newer proposal']);
        $change = RailRouteChange::create($data + ['proposed_by' => $request->user()->id, 'status' => 'pending']);
        Lockdown::log('payment rail change proposed', ['change' => $change->id] + $data);

        return back()->with('status', 'Proposed. A second person must approve it before any payment moves differently.');
    }

    /** A different person approves (fresh password): the route changes for new payments from now. */
    public function approve(Request $request, RailRouteChange $change)
    {
        abort_if($change->proposed_by === $request->user()->id, 403, 'A second person must approve a change you proposed.');
        DB::transaction(function () use ($request, $change) {
            $c = RailRouteChange::whereKey($change->id)->lockForUpdate()->firstOrFail();
            if ($c->status !== 'pending') {
                throw ValidationException::withMessages(['change' => 'This change is already '.$c->status.'.']);
            }
            $this->assertReady($c->rail);
            RailRoute::updateOrCreate(['movement' => $c->movement], [
                'rail' => $c->rail, 'fallback' => $c->fallback, 'audience' => $c->audience,
                'approved_by' => $request->user()->id, 'approved_at' => now(),
            ]);
            $c->update(['status' => 'approved', 'decided_by' => $request->user()->id, 'decided_at' => now()]);
        });
        Lockdown::log('payment rail change approved', ['change' => $change->id, 'movement' => $change->movement, 'rail' => $change->rail, 'audience' => $change->audience]);

        return back()->with('status', RailRoute::MOVEMENTS[$change->movement][0].' now runs on '.RailRoute::RAILS[$change->rail].' for new payments.');
    }

    /** The approver turns it down (with a reason), or the proposer withdraws it. */
    public function reject(Request $request, RailRouteChange $change)
    {
        $data = $request->validate(['note' => 'nullable|string|max:300']);
        abort_unless($change->status === 'pending', 422);
        $own = $change->proposed_by === $request->user()->id;
        $change->update(['status' => $own ? 'withdrawn' : 'rejected', 'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $data['note'] ?? null]);
        Lockdown::log('payment rail change '.($own ? 'withdrawn' : 'rejected'), ['change' => $change->id]);

        return back()->with('status', $own ? 'Withdrawn.' : 'Turned down.');
    }

    /**
     * Cloud9 sandbox checks, straight against the API (no ledger, no customer): read the wallets, send an M-PESA prompt
     * of KES 20 to the staff member's own number, or pay KES 10 to it. Sandbox only: never moves real money.
     */
    public function test(Request $request, Cloud9Rail $rail)
    {
        $data = $request->validate(['check' => 'required|in:wallets,prompt,payout,status', 'id' => 'nullable|string|max:20', 'kind' => 'nullable|in:deposit,payout']);
        $c = (array) Integrations::credentials('cloud9');
        if (($c['environment'] ?? 'sandbox') !== 'sandbox' && ! in_array($data['check'], ['wallets', 'status'], true)) {   // live: read-only checks only
            throw ValidationException::withMessages(['check' => 'Test payments run only against the Cloud9 sandbox.']);
        }
        $phone = preg_replace('/\D/', '', (string) $request->user()->phone);
        if (in_array($data['check'], ['prompt', 'payout'], true) && ! $phone) {
            throw ValidationException::withMessages(['check' => 'Add your M-PESA number to your profile first: the test pays you.']);
        }
        $ref = 'SHTEST'.strtoupper(substr(md5(uniqid('', true)), 0, 6));
        try {
            $res = match ($data['check']) {
                'wallets' => $rail->http()->get('wallets/'),
                'prompt' => $rail->http()->post('payin/deposits/init/', ['country' => 'KE', 'currency' => 'KES', 'amount' => 20, 'phone_number' => $phone,
                    'provider' => 'MPESA-C2B', 'reference' => $ref, 'narration' => 'Sharet', 'callback_url' => \App\Integrations\Cloud9\Cloud9Rail::callbackUrl()]),
                'payout' => $rail->http()->post('payout/payouts/init/', ['country' => 'KE', 'currency' => 'KES', 'amount' => 10, 'provider' => 'MPESA-B2C',
                    'account' => $phone, 'reference' => $ref, 'narration' => 'Sharet test', 'callback_url' => \App\Integrations\Cloud9\Cloud9Rail::callbackUrl()]),
                'status' => $rail->http()->get(($data['kind'] === 'payout' ? 'payout/payouts/' : 'payin/deposits/').$data['id'].'/'),
            };
            $body = $res->json();
            $result = ['check' => $data['check'], 'ok' => $res->successful(), 'status' => $res->status(),
                'summary' => $this->summary($data['check'], $res->successful(), (array) $body), 'body' => json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)];
        } catch (Throwable $e) {
            $result = ['check' => $data['check'], 'ok' => false, 'status' => 0, 'summary' => $e->getMessage(), 'body' => null];
        }
        Lockdown::log('cloud9 sandbox check', ['check' => $data['check'], 'ok' => $result['ok']]);

        return back()->with('cloud9_test', $result);
    }

    /** Every request on every rail, newest first, with the Sharet reference beside the partner's id and receipt. */
    public function activity(Request $request)
    {
        $rail = in_array($request->query('rail'), array_keys(RailRoute::RAILS), true) ? $request->query('rail') : null;
        $status = in_array($request->query('status'), ['pending', 'succeeded', 'failed', 'unknown'], true) ? $request->query('status') : null;
        $requests = RailRequest::query()->when($rail, fn ($q) => $q->where('rail', $rail))->when($status, fn ($q) => $q->where('status', $status))
            ->latest('id')->paginate(30)->withQueryString();
        $orders = RampOrder::whereIn('uuid', $requests->pluck('meta.order')->filter()->unique())->get()->keyBy('uuid');

        $today = RailRequest::where('created_at', '>=', now('Africa/Nairobi')->startOfDay()->utc())->get(['rail', 'status', 'meta', 'created_at', 'completed_at']);
        $stats = $today->groupBy('rail')->map(fn ($rows) => [
            'done' => $rows->where('status', 'succeeded')->count(),
            'final' => $rows->whereIn('status', ['succeeded', 'failed'])->count(),
            'charges' => $rows->sum(fn ($r) => (int) ($r->meta['charge'] ?? 0)),
            'median' => $rows->filter(fn ($r) => $r->completed_at)->map(fn ($r) => $r->completed_at->diffInSeconds($r->created_at, true))->median(),
        ]);

        return view('admin.rails.activity', compact('requests', 'orders', 'stats', 'rail', 'status'));
    }

    /** Rails a route can use here: the simulator only where it is allowed (never real money). */
    private function choosable(): array
    {
        $rails = RailRoute::RAILS;
        if (app()->isProduction() && ! config('rails.simulator.allow_in_production')) {
            unset($rails['simulator']);
        }

        return $rails;
    }

    /** A rail can only be switched on once it is connected. */
    private function assertReady(string $rail): void
    {
        $ready = match ($rail) {
            'cloud9' => filled(Integrations::credentials('cloud9')['api_key'] ?? null),
            'daraja' => (bool) Integrations::mpesa()[0],
            default => true,
        };
        if (! $ready) {
            throw ValidationException::withMessages(['rail' => RailRoute::RAILS[$rail].' is not connected yet: add its keys in Integrations first.']);
        }
    }

    private function summary(string $check, bool $ok, array $b): string
    {
        if (! $ok) {
            return 'Refused: '.($b['error'] ?? $b['errors'][0]['detail'] ?? $b['detail'] ?? 'see the response');
        }

        return match ($check) {
            'wallets' => collect($b['results'] ?? [])->map(fn ($w) => $w['wallet_id'].' '.$w['wallet_type'].' '.$w['currency'].' '.$w['available_balance']
                .(isset($w['mpesa_paybill']['paybill_number']) ? ' · paybill '.$w['mpesa_paybill']['paybill_number'].' account '.$w['mpesa_paybill']['account'] : ''))->implode("\n") ?: 'No wallets.',
            'prompt' => 'Prompt sent: deposit '.($b['id'] ?? '?').' is '.($b['status'] ?? '?').'. Check your phone, then check its status.',
            'payout' => 'Payout '.($b['id'] ?? '?').' is '.($b['status'] ?? '?').(isset($b['charge']) ? ' · charge KES '.$b['charge'] : '').'.',
            'status' => ($b['id'] ?? '?').' is '.($b['status'] ?? '?').(! empty($b['provider_reference']) ? ' · M-PESA '.$b['provider_reference'] : '').(! empty($b['message']) ? ' · '.$b['message'] : ''),
        };
    }

    public static function money(int $cents): string
    {
        return 'KES '.Money::format($cents);
    }
}
