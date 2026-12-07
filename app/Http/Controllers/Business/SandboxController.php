<?php

namespace App\Http\Controllers\Business;

use App\Http\Controllers\Controller;
use App\Ledger\Ledger;
use App\Ledger\Money;
use App\Models\Company;
use App\Models\LedgerPosting;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Sandbox\Sandbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Business › Sandbox: an approved business tries the real payment engine with play money (App\Sandbox\Sandbox).
 * Add play money (as if a customer paid by M-PESA), pay a phone, paybill, till, bank or a test @name, and see each
 * payment and its ledger lines. Nothing here is real money and nothing here reaches anyone.
 */
class SandboxController extends Controller
{
    public const MAX_PLAY_MONEY = 1_000_000;   // shillings per top-up

    public function index(Request $request)
    {
        $company = $this->company($request);
        $status = Sandbox::status($company);
        $data = $status === 'approved' ? Sandbox::run($company, fn (User $wallet) => $this->snapshot($wallet)) : null;

        return view('business.sandbox', [
            'company' => $company, 'status' => $status, 'missing' => Sandbox::missing($company), 'state' => $company->settings['sandbox'] ?? [],
            'data' => $data, 'tests' => Sandbox::TEST_WALLETS, 'banks' => config('pricing.banks'),
        ]);
    }

    public function ask(Request $request): JsonResponse
    {
        $company = $this->company($request);
        if (Sandbox::approved($company)) {
            return response()->json(['message' => 'Your sandbox is already open.']);
        }
        if ($missing = Sandbox::missing($company)) {
            return response()->json(['message' => 'First: '.implode('; ', $missing).'.'], 422);
        }
        Sandbox::request($company, $request->user());

        return response()->json(['message' => 'Asked. Our team opens your sandbox after a quick look, usually within a working day.']);
    }

    /** Play money in, as if a customer paid the business by M-PESA. */
    public function money(Request $request): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|integer|min:10|max:'.self::MAX_PLAY_MONEY, 'phone' => 'nullable|string|max:20']);
        $order = Sandbox::run($this->company($request), function (User $wallet) use ($data) {
            $orders = app(RampOrders::class);
            $o = $orders->confirm($orders->topUp($wallet, (string) $data['amount'], ($data['phone'] ?? null) ?: '0712000001'));

            return $this->settle($orders, $o);
        });

        return response()->json(['message' => $order->status === 'paid' ? 'Play money added: KES '.Money::format($order->amount).'.' : 'That top-up '.$order->status.': '.($order->failure ?: 'see below').'.']);
    }

    /** Pay out of the sandbox wallet: a phone, paybill, till, bank or a test @name. */
    public function pay(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => 'required|in:phone,paybill,till,bank,sharet', 'amount' => 'required|integer|min:10|max:'.self::MAX_PLAY_MONEY,
            'phone' => 'nullable|string|max:20', 'paybill' => 'nullable|string|max:10', 'till' => 'nullable|string|max:10',
            'account' => 'nullable|string|max:30', 'bank' => 'nullable|string|max:40', 'handle' => 'nullable|string|max:40', 'note' => 'nullable|string|max:140',
        ]);
        $order = Sandbox::run($this->company($request), function (User $wallet) use ($data) {
            $orders = app(RampOrders::class);
            if ($data['type'] === 'sharet') {
                return $orders->transfer($wallet, (string) $data['handle'], (string) $data['amount'], $data['note'] ?? null);
            }
            $o = $orders->quote($wallet, $data['type'], array_filter($data, fn ($v) => $v !== null), (string) $data['amount'], $data['note'] ?? null, 'wallet');

            return $this->settle($orders, $orders->confirm($o));
        });

        return response()->json(['message' => match ($order->status) {
            'paid' => 'Paid KES '.Money::format($order->amount).' (fee KES '.Money::format($order->total - $order->amount).'). '.$order->sharetReference(),
            'failed', 'refunded' => 'It failed, as a real one would: '.($order->failure ?: 'the rail refused it').' Your play money is back.',
            default => 'It is '.$order->status.': it will settle on the next check.',
        }]);
    }

    /** The simulator answers at once in the sandbox: ask it until the payment is final (a few checks). */
    private function settle(RampOrders $orders, RampOrder $o): RampOrder
    {
        for ($i = 0; $i < 4 && ! $o->final(); $i++) {
            $o = $orders->refresh($o);
        }

        return $o;
    }

    private function snapshot(User $wallet): array
    {
        $account = app(Ledger::class)->account('2100', $wallet);
        $orders = RampOrder::where(fn ($q) => $q->where('user_id', $wallet->id)->orWhere('recipient_user_id', $wallet->id))->latest('id')->limit(20)->get();
        $lines = LedgerPosting::with('journal')->where('account_id', $account->id)->latest('id')->limit(20)->get();

        return [
            'balance' => Money::format($account->available()),
            'handle' => $wallet->handle,
            'orders' => $orders->map(fn (RampOrder $o) => $o->present($wallet) + ['ref' => $o->sharetReference(), 'charges' => Money::format($o->total - $o->amount), 'at' => $o->created_at?->timezone('Africa/Nairobi')->format('j M, H:i')])->all(),
            'lines' => $lines->map(fn (LedgerPosting $p) => [
                'at' => $p->created_at?->timezone('Africa/Nairobi')->format('j M, H:i:s'), 'type' => $p->journal?->type, 'memo' => $p->journal?->memo,
                'amount' => ($p->amount < 0 ? '+' : '−').Money::format(abs($p->amount)),   // 2100 is a liability: a credit is money in
            ])->all(),
        ];
    }

    private function company(Request $request): Company
    {
        $company = $request->user()->company;
        abort_unless($company && $company->hasUser($request->user()), 404);

        return $company;
    }
}
