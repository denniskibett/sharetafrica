<?php

namespace App\Http\Controllers;

use App\Api\Connections;
use App\Models\ApiConnection;
use Illuminate\Http\Request;

/**
 * The person's side of connected accounts (docs/v2/INTEGRATION.md §6): the consent page /connect/{token}, and
 * Account › Connected apps where they can disconnect at any time. Owners of a business also choose the business wallet on
 * the consent page, and see and disconnect its connections in Business settings.
 */
class ConnectConsentController extends Controller
{
    public function __construct(private Connections $connections) {}

    public function show(Request $request, string $token)
    {
        $c = ApiConnection::where('token', $token)->with(['platform.company', 'company'])->firstOrFail();
        if (! $request->user()) {
            session()->put('url.intended', route('connect.show', $token));
        }
        // Accounts this person may connect: their own, and business wallets they own (Connections::businessesFor)
        $businesses = $request->user() ? Connections::businessesFor($request->user())->map(fn ($pair) => [
            'sharet_id' => $pair[0]->sharet_id, 'name' => $pair[0]->name, 'handle' => '@'.\App\Support\Handle::for($pair[0]->walletUser()),
            'approvals' => $c->status === 'pending' ? Connections::approvalsNeeded($c) : 1,
        ])->all() : [];

        return view('connect.show', ['c' => $c, 'platform' => $this->platformName($c), 'businesses' => $businesses,
            'canApproveNext' => Connections::canApproveNext($c, $request->user())]);
    }

    public function approve(Request $request, string $token)
    {
        $data = $request->validate(['pin' => ['required', 'string', 'max:8'], 'account' => ['nullable', 'string', 'max:20']]);
        $c = $this->connections->approve(ApiConnection::where('token', $token)->firstOrFail(), $request->user(), $data['pin'], $data['account'] ?? null);

        // Waiting for a second person at the business: stay on the page, which says who still has to approve
        return $c->return_url && $c->status === 'active'
            ? redirect()->away($c->return_url.(str_contains($c->return_url, '?') ? '&' : '?').http_build_query(['connection' => $c->public_id, 'status' => 'active']))
            : redirect()->route('connect.show', $token);
    }

    public function decline(Request $request, string $token)
    {
        $c = $this->connections->decline(ApiConnection::where('token', $token)->firstOrFail(), $request->user());

        return $c->return_url
            ? redirect()->away($c->return_url.(str_contains($c->return_url, '?') ? '&' : '?').http_build_query(['connection' => $c->public_id, 'status' => 'declined']))
            : redirect()->route('connect.show', $token);
    }

    public function index(Request $request)
    {
        $rows = ApiConnection::where('account_user_id', $request->user()->id)->where('status', 'active')->with('platform.company')->latest('approved_at')->get();

        return view('connect.index', ['rows' => $rows, 'name' => fn (ApiConnection $c) => $this->platformName($c)]);
    }

    public function revoke(Request $request, ApiConnection $connection)
    {
        abort_unless($connection->account_user_id === $request->user()->id, 404);
        $this->connections->revoke($connection);

        return back()->with('status', 'Disconnected. '.$this->platformName($connection).' can no longer act for your account.');
    }

    /** Business settings › Connected apps: the owners of the business see the platforms connected to its wallet. */
    public function business(Request $request)
    {
        $company = $this->ownedCompany($request);

        return response()->json(['data' => ApiConnection::where('company_id', $company->id)->whereIn('status', ['active', 'awaiting_approval'])
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('expires_at', '>', now()))
            ->with('platform.company')->latest('id')->limit(100)->get()->map(fn (ApiConnection $c) => [
                'id' => $c->id, 'platform' => $this->platformName($c), 'status' => $c->status, 'environment' => $c->environment,
                'scopes' => collect($c->scopes)->map(fn ($s) => $s === 'collect' ? 'collect payments for the business' : 'send money from the business wallet')->join(' and '),
                'approvals' => count((array) $c->approvals).' of '.$c->approvals_needed,
                'since' => $c->approved_at?->timezone('Africa/Nairobi')->format('j M Y'),
                'url' => $c->status === 'awaiting_approval' ? route('connect.show', $c->token) : null,
            ])]);
    }

    /** An owner of the business disconnects a platform from the business wallet. The platform is told (account.disconnected). */
    public function revokeBusiness(Request $request, ApiConnection $connection)
    {
        $company = $this->ownedCompany($request);
        abort_unless($connection->company_id === $company->id, 404);
        if ($connection->status === 'awaiting_approval') {
            $connection->update(['status' => 'declined']);
        } else {
            $this->connections->revoke($connection);
        }
        $message = 'Disconnected. '.$this->platformName($connection).' can no longer act for '.$company->name.'.';

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('status', $message);
    }

    /** The person's business (the one on their settings page, else their team's), if they are one of its owners; otherwise 403. */
    private function ownedCompany(Request $request): \App\Models\Company
    {
        $user = $request->user();
        $companyId = $user->company_id ?: \App\Business\Team::membership($user)?->company_id;
        $company = $companyId ? \App\Models\Company::find($companyId) : null;
        abort_unless($company, 404);
        \App\Business\Team::ensureOwner($company);
        $m = \App\Models\BusinessMember::where('company_id', $company->id)->where('user_id', $user->id)->first();
        abort_unless($m && $m->role === 'owner', 403);

        return $company;
    }

    private function platformName(ApiConnection $c): string
    {
        return $c->platform?->company?->name ?? $c->platform?->name ?? 'This app';
    }
}
