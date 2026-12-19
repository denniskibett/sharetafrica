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

    public function destroy(Request $request, int $id): JsonResponse
    {
        Payee::where('user_id', $request->user()->id)->findOrFail($id)->delete();

        return response()->json(['message' => 'Removed. Your past payments stay in Activity.']);
    }

    private function rules(): array
    {
        return ['name' => 'sometimes|string|min:1|max:80', 'category' => ['sometimes', 'nullable', Rule::in(Payees::CATEGORIES)],
            'tag' => ['sometimes', Rule::in(['personal', 'business'])], 'pinned' => 'sometimes|boolean'];
    }
}
