<?php

namespace App\Http\Controllers\Mobile;

use App\Business\Businesses;
use App\Http\Controllers\Controller;
use App\Ledger\Money;
use App\Ramp\RampOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** My businesses in the app (v2.29), /api/mobile/v1/businesses…: list and switch, add one, fund one. Docs: docs/v2/MOBILE-API.md § My businesses. */
class BusinessesController extends Controller
{
    public function __construct(private Businesses $businesses, private RampOrders $orders) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->businesses->listing($request->user()) + [
            'types' => collect(Businesses::TYPES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'can_add' => Businesses::notVerifiedReason($request->user()) === null, 'cannot_add_reason' => Businesses::notVerifiedReason($request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $company = $this->businesses->add($request->user(), $request->only(['name', 'type']), $request);

        return response()->json(['business' => collect($this->businesses->listing($request->user()->fresh())['businesses'])->firstWhere('id', $company->id),
            'next' => 'verify_business', 'message' => $company->name.' is added and you are its owner. Add its details and documents so Sharet can verify it.'], 201);
    }

    /** {business}: a company id, or 0 / "personal" for the personal account. */
    public function switch(Request $request, string $business): JsonResponse
    {
        $id = $business === 'personal' ? 0 : (ctype_digit($business) ? (int) $business : abort(404));
        $company = $this->businesses->switch($request->user(), $id, $request);

        return response()->json($this->businesses->listing($request->user()->fresh()) + ['message' => $company ? 'Now working in '.$company->name.'.' : 'Back to your personal account.']);
    }

    /** The funding screen for one business: both balances, its paybill number and what this person may do. */
    public function fund(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $m = Businesses::memberships($user)->firstWhere('company_id', $id) ?? abort(403, 'You are not a member of that business.');
        $wallet = $m->company->walletUser();
        $account = Businesses::accountNumber($m->company);

        return response()->json(['business' => ['id' => $id, 'name' => $m->company->name, 'role' => $m->role, 'verified' => (bool) $m->company->verified_at,
            'handle' => \App\Support\Handle::for($wallet), 'balance' => Money::format($this->orders->walletBalance($wallet))],
            'personal_balance' => Money::format($this->orders->walletBalance($user)),
            'account_number' => $account,
            'can' => ['mpesa' => in_array($m->role, Businesses::CAN_FUND, true) && $m->company->verified_at !== null,
                'move_in' => in_array($m->role, Businesses::CAN_FUND, true) && $m->company->verified_at !== null,
                'move_out' => $m->role === 'owner' && $m->company->verified_at !== null]]);
    }

    public function mpesa(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|string|max:20']);
        $o = $this->businesses->fundMpesa($request->user(), $id, $data['amount']);

        return response()->json(['order' => $o->present($o->user), 'message' => 'Check your phone and enter your M-PESA PIN.'], 201);
    }

    public function moveIn(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|string|max:20', 'pin' => 'required|string']);
        $o = $this->businesses->moveIn($request->user(), $id, $data['amount'], $data['pin'], $this->ref($request));

        return response()->json(['order' => $o->present($request->user()), 'message' => $o->status === 'held' ? 'Sharet is checking this move. Nothing has moved yet.' : 'Moved to the business. No fee.'], 201);
    }

    public function moveOut(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|string|max:20', 'pin' => 'required|string']);
        $o = $this->businesses->moveOut($request->user(), $id, $data['amount'], $data['pin'], $this->ref($request));

        return response()->json(['order' => $o->present($request->user()), 'message' => $o->status === 'held' ? 'Sharet is checking this move. Nothing has moved yet.' : 'Moved to your personal wallet. No fee.'], 201);
    }

    /** The app's Idempotency-Key (a UUID) doubles as the order id, so a replay can never post twice even past the key cache. */
    private function ref(Request $request): ?string
    {
        $key = (string) $request->header('Idempotency-Key');

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) ? strtolower($key) : null;
    }
}
