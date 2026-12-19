<?php

namespace App\Http\Controllers;

use App\Business\Businesses;
use App\Business\Team;
use App\Ledger\Money;
use App\Ramp\RampOrders;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** My businesses on the web (v2.29): add one, switch between them, fund them. The rules live in App\Business\Businesses. */
class BusinessesController extends Controller
{
    public function __construct(private Businesses $businesses, private RampOrders $orders) {}

    public function create(Request $request)
    {
        return view('businesses.create', ['types' => Businesses::TYPES, 'blocked' => Businesses::notVerifiedReason($request->user())]);
    }

    public function store(Request $request): RedirectResponse
    {
        $company = $this->businesses->add($request->user(), $request->only(['name', 'type']), $request);

        return redirect()->route('settings.company')->with('success', $company->name.' is added and you are its owner. Now give its details and documents so Sharet can verify it.');
    }

    public function switch(Request $request): RedirectResponse
    {
        $data = $request->validate(['business' => ['required', 'string', 'max:20']]);
        $id = $data['business'] === 'personal' ? null : (int) $data['business'];
        $company = $this->guard(fn () => $this->businesses->switch($request->user(), $id, $request), 'business');
        if ($company instanceof RedirectResponse) {
            return $company;
        }

        return redirect()->route('dashboard')->with('success', $company ? 'Now working in '.$company->name.'.' : 'Back to your personal account.');
    }

    /** Fund the business you are working in (or ?business=<id>). */
    public function fund(Request $request)
    {
        $user = $request->user();
        $id = (int) ($request->query('business') ?: $user->company_id);
        $m = $id ? Businesses::memberships($user)->firstWhere('company_id', $id) : null;
        if (! $m) {
            return redirect()->route('businesses.create')->with('success', 'Add a business first, or switch into one from the menu at the top.');
        }
        $wallet = $m->company->walletUser();
        $account = Businesses::accountNumber($m->company);

        return view('businesses.fund', [
            'member' => $m, 'company' => $m->company, 'balance' => Money::format($this->orders->walletBalance($wallet)),
            'personal' => Money::format($this->orders->walletBalance($user)), 'handle' => \App\Support\Handle::for($wallet),
            'account' => $account, 'canFund' => in_array($m->role, Businesses::CAN_FUND, true), 'owner' => $m->role === 'owner',
            'verified' => (bool) $m->company->verified_at, 'ref' => (string) \Illuminate\Support\Str::uuid(),
        ]);
    }

    public function mpesa(Request $request, int $company): RedirectResponse
    {
        $data = $request->validate(['amount' => ['required', 'string', 'max:20']]);
        $o = $this->guard(fn () => $this->businesses->fundMpesa($request->user(), $company, $data['amount']));
        if ($o instanceof RedirectResponse) {
            return $o;
        }

        return back()->with('success', 'Check your phone and enter your M-PESA PIN to put KES '.Money::format($o->total).' into the business. It shows here when it lands.');
    }

    public function moveIn(Request $request, int $company): RedirectResponse
    {
        $data = $request->validate(['amount' => ['required', 'string', 'max:20'], 'pin' => ['required', 'string'], 'ref' => ['nullable', 'uuid']]);
        $o = $this->guard(fn () => $this->businesses->moveIn($request->user(), $company, $data['amount'], $data['pin'], $data['ref'] ?? null));
        if ($o instanceof RedirectResponse) {
            return $o;
        }

        return redirect()->route('businesses.fund', ['business' => $company])->with('success', $o->status === 'held'
            ? 'Sharet is checking this move. Usually within an hour; nothing has moved yet.' : 'Moved KES '.Money::format($o->amount).' from your personal wallet to the business. No fee.');
    }

    public function moveOut(Request $request, int $company): RedirectResponse
    {
        $data = $request->validate(['amount' => ['required', 'string', 'max:20'], 'pin' => ['required', 'string'], 'ref' => ['nullable', 'uuid']]);
        $o = $this->guard(fn () => $this->businesses->moveOut($request->user(), $company, $data['amount'], $data['pin'], $data['ref'] ?? null));
        if ($o instanceof RedirectResponse) {
            return $o;
        }

        return redirect()->route('businesses.fund', ['business' => $company])->with('success', $o->status === 'held'
            ? 'Sharet is checking this move. Usually within an hour; nothing has moved yet.' : 'Moved KES '.Money::format($o->amount).' from the business to your personal wallet. No fee.');
    }

    /** The team rules answer with JSON for the app; on the web the same message comes back on the form. */
    private function guard(callable $do, string $field = 'amount'): mixed
    {
        try {
            return $do();
        } catch (HttpResponseException $e) {
            return back()->withInput()->withErrors([$field => $e->getResponse()->getData(true)['message'] ?? 'Not allowed.']);
        }
    }
}
