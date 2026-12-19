<?php

namespace App\Http\Controllers;

use App\Models\Payee;
use App\Support\Payees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Saved payees, for the app (api/mobile/v1/payees) and the web dashboard (/payees): JSON both ways. */
class PayeeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => Payees::forUser($request->user())->map(fn ($p) => Payees::present($p))->values(),
            'categories' => Payees::CATEGORIES]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + ['type' => ['required', Rule::in(Payees::TYPES)], 'destination' => 'required|array']);
        abort_if(\App\Models\Payee::where('user_id', $request->user()->id)->count() >= 200, 422, 'You can save up to 200 payees.');

        return response()->json(Payees::present(Payees::save($request->user(), $data)), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $payee = Payee::where('user_id', $request->user()->id)->findOrFail($id);

        return response()->json(Payees::present(Payees::save($request->user(), $request->validate($this->rules()), $payee)));
    }

    /** One payee with totals and history (app and web). The web page itself is /payees/{id} without JSON. */
    public function show(Request $request, int $id)
    {
        $payee = Payee::where('user_id', $request->user()->id)->findOrFail($id);
        if (! $request->expectsJson() && ! $request->routeIs('api.*')) {
            return view('payees.show', ['payeeId' => $payee->id]);
        }

        return response()->json(Payees::detail($request->user(), $payee) + ['categories' => Payees::CATEGORIES]);
    }

    /** Deleting a payee that has schedules asks first: send cancel_schedules=true to end them too. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $payee = Payee::where('user_id', $request->user()->id)->findOrFail($id);
        $active = \App\Models\ScheduledPayment::where('payee_id', $payee->id)->whereIn('status', ['active', 'paused'])->get();
        if ($active->isNotEmpty() && ! $request->boolean('cancel_schedules')) {
            return response()->json(['error' => 'has_schedules', 'message' => 'This payee has scheduled payments. Delete it and cancel them too?',
                'schedules' => $active->map(fn ($s) => \App\Schedules\Schedules::present($s))->values()], 409);
        }
        \App\Schedules\Schedules::cancelForPayee($payee);
        $payee->delete();

        return response()->json(['message' => 'Removed. Your past payments stay in Activity.']);
    }

    private function rules(): array
    {
        return ['name' => 'sometimes|string|min:1|max:80', 'category' => ['sometimes', 'nullable', Rule::in(Payees::CATEGORIES)],
            'tag' => ['sometimes', Rule::in(['personal', 'business'])], 'for' => ['sometimes', 'nullable', 'regex:/^(personal|\d+)$/'], 'pinned' => 'sometimes|boolean'];
    }
}
