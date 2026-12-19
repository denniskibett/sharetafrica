<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ProfileController;
use App\Support\Kyc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** In-app verification (v2.28): the same photos, checks and review as the website, one photo per call. */
class KycController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->state($request));
    }

    public function upload(Request $request, string $type): JsonResponse
    {
        abort_unless(in_array($type, Kyc::VERIFY, true), 404);
        $res = app(ProfileController::class)->uploadDocument($request, $type);   // same rules, storage and checks as the web
        if ($res->getStatusCode() >= 400) {
            return $res;
        }

        return response()->json($this->state($request) + ['message' => $res->getData(true)['message'] ?? null]);
    }

    private function state(Request $request): array
    {
        $user = $request->user()->fresh();
        $kyc = Kyc::data($user);

        return [
            'level' => in_array($user->kyc_level, ['basic', 'standard'], true) ? $user->kyc_level : 'none',
            'review' => $kyc['review']['status'] ?? 'none',
            'reason' => ($kyc['review']['status'] ?? null) === 'rejected' ? ($kyc['review']['reason'] ?? null) : null,
            'documents' => collect(Kyc::VERIFY)->map(fn ($t) => ['type' => $t, 'label' => Kyc::DOCUMENTS[$t][0], 'hint' => Kyc::DOCUMENTS[$t][1],
                'kind' => Kyc::DOCUMENTS[$t][2], 'uploaded' => filled($kyc['documents'][$t]['path'] ?? null)])->values(),
        ];
    }
}
