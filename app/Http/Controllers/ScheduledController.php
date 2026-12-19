<?php

namespace App\Http\Controllers;

use App\Models\Payee;
use App\Models\ScheduledPayment;
use App\Schedules\Schedules;
use App\Support\Payees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Scheduled payments: the web page (/pay/scheduled) and the same JSON for the app (/api/mobile/v1/scheduled). */
class ScheduledController extends Controller
{
    public function page(Request $request)
    {
        return view('scheduled.index', ['prefill' => $request->integer('payee')]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => ScheduledPayment::where('user_id', $user->id)->whereIn('status', ['active', 'paused'])->orderBy('next_run_at')->get()
            ->map(fn ($s) => Schedules::present($s))->values(), 'upcoming' => Schedules::upcoming($user), 'categories' => Payees::CATEGORIES]);
    }

    public function upcoming(Request $request): JsonResponse
    {
        return response()->json(Schedules::upcoming($request->user(), min(90, max(7, $request->integer('days', 30)))));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $data = $this->withApprover($request, $data);
        abort_if(ScheduledPayment::where('user_id', $request->user()->id)->whereIn('status', ['active', 'paused'])->count() >= 50, 422, 'You can have up to 50 scheduled payments.');

        return response()->json(['schedule' => Schedules::present(Schedules::create($request->user(), $data)), 'approved_with' => $this->how,
            'message' => $data['mode'] === 'auto_pay' ? 'Auto-pay is on. We will tell you the day before.' : 'Done. We will remind you on the day.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $s = $this->owned($request, $id);
        abort_if($s->status === 'ended', 404);
        $data = $request->validate($this->rules(false));
        $data = $this->withApprover($request, $data);

        return response()->json(['schedule' => Schedules::present(Schedules::update($request->user(), $s, $data)), 'approved_with' => $this->how]);
    }

    public function action(Request $request, int $id, string $action): JsonResponse
    {
        $s = $this->owned($request, $id);
        match ($action) {
            'pause' => Schedules::pause($s),
            'resume' => $this->resume($request, $s),
            'skip' => Schedules::skip($s),
        };

        return response()->json(['schedule' => Schedules::present($s->fresh()), 'message' => match ($action) {
            'pause' => 'Paused until you turn it on.', 'resume' => 'Turned on.', 'skip' => 'Skipped this time only.'}]);
    }

    private function resume(Request $request, ScheduledPayment $s): void
    {
        abort_if(Schedules::restricted($request->user()), 422, 'Your account is restricted, so schedules stay paused for now.');
        Schedules::resume($s);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        Schedules::cancel($this->owned($request, $id));

        return response()->json(['message' => 'Cancelled. Past payments stay in Activity.']);
    }

    /** The reminder's link: the money panel on Home, ready to pay this bill. */
    public function open(Request $request, int $id)
    {
        $s = $this->owned($request, $id);

        return redirect()->route('dashboard', ['panel' => 'send', 'schedule' => $s->id, 'type' => $s->dest_type, 'amount' => intdiv($s->amount, 100)] + array_filter((array) $s->destination,
            fn ($v, $k) => ! in_array($k, ['ref', 'name'], true) && is_scalar($v), ARRAY_FILTER_USE_BOTH));
    }

    private ?string $how = null;   // 'pin' | 'phone_lock' | 'quick_pay' when this request approved an auto-pay, else null

    /** Auto-pay is approved with the PIN, or (app) the phone's fingerprint/lock within its limit: same rule as a payment. */
    private function withApprover(Request $request, array $data): array
    {
        $this->how = null;
        $data['approver'] = function (int $cents) use ($request) {
            $this->how = \App\Support\QuickPay::approve($request, $request->user(), $cents, 'auto_pay');
        };

        return $data;
    }

    private function owned(Request $request, int $id): ScheduledPayment
    {
        return ScheduledPayment::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function rules(bool $create): array
    {
        $r = $create ? 'required' : 'sometimes';

        return [
            'payee_id' => [$r, 'integer', Rule::exists('payees', 'id')->where('user_id', request()->user()->id)],
            'amount' => [$r, 'string', 'max:20'], 'tag' => ['sometimes', Rule::in(['personal', 'business'])], 'for' => ['sometimes', 'nullable', 'regex:/^(personal|\d+)$/'], 'category' => ['sometimes', 'nullable', Rule::in(Payees::CATEGORIES)],
            'frequency' => [$r, Rule::in(Schedules::FREQUENCIES)], 'interval' => 'sometimes|integer|min:2|max:12', 'day' => 'sometimes|nullable|integer|min:1|max:31',
            'start_date' => [$r, 'date'], 'end_mode' => ['sometimes', Rule::in(['never', 'after_n', 'on_date'])], 'end_after' => 'sometimes|nullable|integer|min:1|max:600',
            'end_date' => 'required_if:end_mode,on_date|nullable|date', 'mode' => [$r, Rule::in(['auto_pay', 'remind_me'])], 'pin' => 'nullable|string|max:8',
        ];
    }
}
