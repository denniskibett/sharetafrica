<?php

namespace App\Http\Controllers;

use App\Models\RampOrder;
use App\Support\Payees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Re-tag a past payment from Activity (Personal/Business and what for): web PATCH /pay/{uuid}/tag, app PATCH /api/mobile/v1/orders/{uuid}/tag. */
class OrderTagController extends Controller
{
    public function update(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['tag' => ['sometimes', Rule::in(['personal', 'business'])], 'category' => ['sometimes', 'nullable', Rule::in(Payees::CATEGORIES)],
            'for' => ['sometimes', 'nullable', 'regex:/^(personal|\d+)$/'], 'always' => 'sometimes|boolean']);
        abort_unless(isset($data['tag']) || array_key_exists('for', $data) && $data['for'] !== null || array_key_exists('category', $data), 422, 'Send a tag, who it is for, or a category.');
        $order = RampOrder::where('uuid', $uuid)->where('user_id', $request->user()->id)->firstOrFail();
        $order = Payees::retag($request->user(), $order, $data['tag'] ?? null, $data['category'] ?? null, (bool) ($data['always'] ?? false), isset($data['for']) ? $data['for'] : null);

        return response()->json(['order' => $order->present($request->user()), 'message' => ($data['always'] ?? false) ? 'Saved. Next time starts this way too.' : 'Updated.']);
    }
}
