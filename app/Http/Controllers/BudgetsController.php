<?php

namespace App\Http\Controllers;

use App\Budgets\Budgets;
use App\Budgets\Savings;
use App\Ledger\Money;
use App\Models\Budget;
use App\Models\SavingsMove;
use App\Support\QuickPay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Budgets and the Savings pot: web page (/budgets) and the same JSON for the app (/api/mobile/v1/budgets). */
class BudgetsController extends Controller
{
    public function page()
    {
        return view('budgets.index');
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(Budgets::overview($request->user()) + ['recap_available' => now('Africa/Nairobi')->day <= 7]);
    }

    public function summary(Request $request): JsonResponse
    {
        return response()->json(Budgets::summary($request->user()));
    }

    public function update(Request $request, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, Budgets::KINDS, true), 404);
        $data = $request->validate(['amount' => 'sometimes|string|max:14', 'name' => 'sometimes|string|min:1|max:40', 'categories' => 'sometimes|nullable|array',
            'categories.*' => 'string|max:32', 'rhythm' => ['sometimes', Rule::in(['weekly', 'monthly', 'off'])], 'round_ups' => 'sometimes|boolean']);
        Budgets::update($request->user(), $kind, $data);

        return response()->json(Budgets::overview($request->user()));
    }

    public function savings(Request $request): JsonResponse
    {
        $user = $request->user();
        Budgets::ensureDefaults($user);
        $b = Budget::where('user_id', $user->id)->where('kind', 'savings')->first();
        $month = now('Africa/Nairobi');
        $presented = Budgets::presentOne($user, $b, collect(), $month);
        $next = $b->rhythm === 'off' ? null : ($b->rhythm === 'weekly' ? 'Reminders weekly' : 'Next top-up reminder 1 '.now('Africa/Nairobi')->addMonthNoOverflow()->format('M'));

        return response()->json($presented + ['next_reminder' => $next, 'note' => 'Savings stay in your wallet account. Withdraw any time, free.',
            'moves' => SavingsMove::where('user_id', $user->id)->latest('id')->limit(30)->get()->map(fn ($m) => [
                'direction' => $m->direction, 'amount' => Money::format($m->amount), 'signed' => ($m->direction === 'in' ? '+' : '−').Money::format($m->amount),
                'source' => $m->source, 'date' => $m->created_at->timezone('Africa/Nairobi')->format('j M Y, H:i')])->values()]);
    }

    public function add(Request $request): JsonResponse
    {
        return $this->move($request, 'in');
    }

    public function withdraw(Request $request): JsonResponse
    {
        return $this->move($request, 'out');
    }

    private function move(Request $request, string $dir): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|string|max:14', 'pin' => 'nullable|string|max:8', 'biometric' => 'sometimes|boolean', 'key' => 'nullable|string|max:80']);
        $user = $request->user();
        $cents = Money::cents(str_replace(',', '', $data['amount']) ?: '0');
        $how = QuickPay::approve($request, $user, $cents, 'savings_'.$dir);   // the PIN, or this phone's fingerprint/lock within its limit
        $key = (string) ($request->header('Idempotency-Key') ?: ($data['key'] ?? Str::uuid()));
        Budgets::ensureDefaults($user);
        $dir === 'in' ? Savings::add($user, $cents, $user->id.':'.$key) : Savings::withdraw($user, $cents, $user->id.':'.$key);

        return response()->json(['approved_with' => $how, 'message' => $dir === 'in' ? 'Added to your savings pot.' : 'Back in your wallet.', 'pot' => Money::format(Savings::balance($user)),
            'wallet' => Money::format(app(\App\Ramp\RampOrders::class)->walletBalance($user))], 201);
    }

    public function roundUps(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        Budgets::update($request->user(), 'savings', ['round_ups' => $data['enabled']]);

        return response()->json(['round_ups' => (bool) $data['enabled']]);
    }

    public function reminders(Request $request): JsonResponse
    {
        $data = $request->validate(['rhythm' => ['required', Rule::in(['weekly', 'monthly', 'off'])], 'amount' => 'sometimes|string|max:14']);
        Budgets::update($request->user(), 'savings', $data);

        return response()->json(['rhythm' => $data['rhythm']]);
    }

    public function recap(Request $request): JsonResponse
    {
        $month = $request->filled('month') ? Carbon::createFromFormat('Y-m', (string) $request->query('month'), 'Africa/Nairobi') : null;

        return response()->json(Budgets::recap($request->user(), $month ?: null));
    }
}
