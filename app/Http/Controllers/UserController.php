<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\User;
use App\Support\Identity;
use App\Support\Kyc;
use App\Support\People;
use App\Support\Table;
use Spatie\Permission\Models\Role;
use Illuminate\Http\Request;

class UserController extends Controller
{
    /**
     * User management. The page is a shell; the table, stat cards and form options come from the
     * same URL as JSON. Filters: ?status=, ?lane=, ?role=; ?search= matches name, email, phone.
     */
    public function index(Request $request)
    {
        if (! $request->wantsJson()) {
            return view('admin.users.index');
        }

        $query = $this->filtered($request)->with(['company:id,name', 'roles:id,name']);
        $lane = $request->query('lane') ?: null;
        $base = fn () => User::query()->when($lane, fn ($q) => $q->where('intent', $lane));
        [$newThisMonth, $delta] = People::growth($lane);

        return Table::respond($request, $query, fn (User $u) => [
            'id' => $u->id,
            'person' => Table::person($u, route('users.show', $u)),
            'phone' => $u->phone,
            'lane' => People::lane($u->intent),
            'role' => $u->roles->pluck('name')->map(fn ($r) => str_replace('_', ' ', $r))->implode(', ') ?: '—',
            'company' => $u->company?->name,
            'status' => People::status($u->onboarding_status),
            'joined' => Table::date($u->created_at),
            'self' => $u->id === $request->user()->id,
        ], ['name', 'email', 'phone'], ['name' => 'name', 'joined' => 'created_at'], [
            'total' => $base()->count(), 'total_delta' => $delta, 'total_hint' => "$newThisMonth new this month",
            'active' => $base()->where('onboarding_status', 'active')->count(), 'active_hint' => 'Fully set up',
            'waiting' => $base()->where('onboarding_status', 'waiting_list')->count(), 'waiting_hint' => $base()->where('onboarding_status', 'invited')->count().' invited',
            'staff' => $base()->role(['super_admin', 'admin', 'support', 'operations'])->count(), 'staff_hint' => 'Admins, support, operations',
            'companies' => $base()->whereNotNull('company_id')->distinct('company_id')->count('company_id'), 'companies_hint' => 'With a company account',
        ], extra: [
            'roles' => Role::orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['id' => $r->id, 'name' => str_replace('_', ' ', $r->name), 'key' => $r->name]),
            'companies' => Company::orderBy('name')->get(['id', 'name']),
            'lanes' => People::LANES,
            'statuses' => collect(People::STATUS)->map(fn ($s) => $s[0]),
        ]);
    }

    /** CSV of the current filter (same filters as the table). */
    public function export(Request $request)
    {
        $users = $this->filtered($request)->with('roles:id,name')->latest()->get();

        return response()->streamDownload(function () use ($users) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Name', 'Email', 'Phone', 'Lane', 'Roles', 'Status', 'Joined']);
            foreach ($users as $u) {
                fputcsv($out, [$u->name, $u->email, $u->phone, People::lane($u->intent), $u->roles->pluck('name')->implode(' '),
                    People::status($u->onboarding_status)['label'], $u->created_at?->toDateString()]);
            }
            fclose($out);
        }, 'sharet-people-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    protected function filtered(Request $request)
    {
        return User::query()
            ->when($request->filled('status'), fn ($q) => $q->where('onboarding_status', $request->query('status')))
            ->when($request->filled('lane'), fn ($q) => $q->where('intent', $request->query('lane')))
            ->when($request->filled('role'), fn ($q) => $q->role($request->query('role')))
            ->when(($term = trim((string) $request->query('search'))) !== '' && $request->routeIs('users.export'),
                fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$term%")->orWhere('email', 'like', "%$term%")->orWhere('phone', 'like', "%$term%")));
    }

    /**
     * Admin › People › Add user (JSON for the modal on admin/users/index). Admin-created accounts
     * are active straight away; a lane role (individual, merchant…) also sets users.intent.
     */
    public function store(Request $request)
    {
        Identity::clean($request);
        $data = $request->validate([
            ...Identity::rules(phoneRequired: false),
            'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::min(8)],
            'role_id' => 'required|exists:roles,id',
            'company_id' => 'nullable|exists:companies,id',
            'status' => 'nullable|boolean',
        ], Identity::MESSAGES);

        $role = \Spatie\Permission\Models\Role::findOrFail($data['role_id']);
        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'phone' => $data['phone'] ?? null,
            'password' => \Illuminate\Support\Facades\Hash::make($data['password']),
            'company_id' => $data['company_id'] ?? null,
            'status' => (bool) ($data['status'] ?? true),
            'onboarding_status' => 'active',
            'intent' => in_array($role->name, ['individual', 'merchant', 'business', 'techie']) ? $role->name : 'undecided',
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return response()->json(['success' => true, 'message' => "{$user->name} added as ".str_replace('_', ' ', $role->name).'.']);
    }

    /** One person: the page is a shell; details, verification and documents come as JSON. */
    public function show(Request $request, User $user)
    {
        if (! $request->wantsJson()) {
            return view('admin.users.show', ['user' => $user]);
        }

        $user->load(['company:id,name', 'roles:id,name']);
        $kyc = Kyc::data($user);
        $progress = Kyc::progress($user);
        $mask = fn ($v) => $v ? str_repeat('•', max(0, strlen($v) - 4)).substr($v, -4) : null;

        return response()->json([
            'person' => Table::person($user) + ['phone' => $user->phone, 'bio' => $user->bio],
            'lane' => People::lane($user->intent),
            'status' => People::status($user->onboarding_status),
            'roles' => $user->roles->map(fn ($r) => ['id' => $r->id, 'name' => str_replace('_', ' ', $r->name)]),
            'company' => $user->company?->name,
            'self' => $user->id === $request->user()->id,
            'waiting' => $user->onboarding_status === 'waiting_list',
            'level' => ['key' => Kyc::refreshLevel($user), 'label' => ['none' => 'Not verified', 'basic' => 'Verified', 'standard' => 'Bank grade'][$user->kyc_level ?? 'none']] + $progress,
            'details' => collect([
                ['Phone (M-Pesa)', $user->phone], ['Email', $user->email], ['Country', $user->country], ['Town', $user->city],
                ['ID document', isset($kyc['id_type']) ? ucwords(str_replace('_', ' ', $kyc['id_type'])) : null], ['ID number', $mask($kyc['id_number'] ?? null)],
                ['Date of birth', $kyc['date_of_birth'] ?? null], ['KRA PIN', $mask($kyc['kra_pin'] ?? null)],
                ['Address', collect([$kyc['address'] ?? null, $kyc['town'] ?? null, $kyc['county'] ?? null])->filter()->implode(', ') ?: null],
                ['Occupation', $kyc['occupation'] ?? null], ['Source of funds', isset($kyc['source_of_funds']) ? ucfirst($kyc['source_of_funds']) : null],
                ['Next of kin', collect([$kyc['next_of_kin_name'] ?? null, $kyc['next_of_kin_phone'] ?? null])->filter()->implode(' · ') ?: null],
                ['Politically exposed', array_key_exists('pep', $kyc) ? ($kyc['pep'] ? 'Yes' : 'No') : null],
            ])->values(),
            'documents' => Kyc::documents($user, 'profile.document'),
            'review' => [
                'status' => $kyc['review']['status'] ?? null,
                'by' => ['checks' => 'Automatic checks', 'staff' => 'Staff: '.($kyc['review']['staff_name'] ?? ''), 'before_checks' => 'Verified before checks existed'][$kyc['review']['by'] ?? ''] ?? null,
                'at' => isset($kyc['review']['at']) ? \Carbon\Carbon::parse($kyc['review']['at'])->timezone('Africa/Nairobi')->format('j M Y, H:i') : null,
                'reason' => $kyc['review']['reason'] ?? null,
                'submitted' => $progress['basic']['submitted'],
                'account_name' => $user->name, 'id_name' => $kyc['full_name'] ?? null,
                'checks' => collect(Kyc::checks($user, $kyc))->map(fn ($c) => ['key' => $c[0], 'label' => $c[1], 'ok' => $c[2], 'note' => $c[3]])->values(),
                'claude' => ['available' => \App\Integrations\Claude\Claude::enabled(), 'assist' => self::assistView($kyc['assist'] ?? null)],
                'history' => collect($kyc['review_history'] ?? [])->reverse()->take(5)->map(fn ($h) => [
                    'status' => $h['status'], 'who' => $h['staff_name'] ?? '', 'reason' => $h['reason'] ?? null,
                    'at' => \Carbon\Carbon::parse($h['at'])->timezone('Africa/Nairobi')->format('j M Y, H:i'),
                ])->values(),
            ],
            'footprint' => \App\Support\Footprint::forStaff($user),
            'stats' => [
                // the ledger is the wallet (19 Dec: the old wallets table showed KES 0 for people paid by @name)
                'balance' => app(\App\Ramp\RampOrders::class)->walletBalance($user) / 100,
                'transactions' => self::paymentsOf($user)->count(),
                'keys' => \App\Models\ApiKey::where('user_id', $user->id)->count(),
                'joined' => $user->created_at?->timezone('Africa/Nairobi')->format('j M Y'),
            ],
            'timeline' => collect([
                ['Joined', $user->created_at], ['Invited', $user->invited_at], ['Onboarded', $user->onboarded_at], ['Sent verification', $user->kyc_submitted_at],
            ])->filter(fn ($t) => $t[1])->sortBy(fn ($t) => $t[1])->map(fn ($t) => [$t[0], $t[1]->timezone('Africa/Nairobi')->format('j M Y, H:i')])->values(),
            'all_roles' => \Spatie\Permission\Models\Role::orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['id' => $r->id, 'name' => str_replace('_', ' ', $r->name)]),
        ]);
    }

    /** Staff approve or reject a person's verification. Rejecting needs a reason the person will see. Logged. */
    public function verify(Request $request, User $user)
    {
        $data = $request->validate([
            'decision' => 'required|in:approve,reject',
            'reason' => 'required_if:decision,reject|nullable|string|max:300',
        ], ['reason.required_if' => 'Say what the person should fix: they will see this.']);
        abort_if($user->is($request->user()), 403, 'You cannot verify your own account.');
        abort_unless(Kyc::progress($user)['basic']['submitted'], 422, 'This person has not sent all their verification photos yet.');
        Kyc::decide($user, $request->user(), $data['decision'], $data['reason'] ?? null);
        \App\Security\Lockdown::log('staff '.$data['decision'].'d a verification', ['person' => $user->id, 'reason' => $data['reason'] ?? null]);

        return response()->json(['message' => $data['decision'] === 'approve' ? "{$user->name} is verified." : "{$user->name} was asked to retake their photos."]);
    }

    /**
     * Staff ask Claude for a second reading of the person's ID photos. Advice only: the review status, the details
     * on file and the level stay exactly as they are; staff still approve or reject above.
     */
    public function readWithClaude(Request $request, User $user)
    {
        abort_if($user->is($request->user()), 403, 'You cannot review your own account.');
        abort_unless(\App\Integrations\Claude\Claude::enabled(), 422, 'Claude is not set up: add the Anthropic key under Integrations.');
        $assist = \App\Integrations\Claude\DocumentReader::assist($user, $request->user());

        return response()->json(['assist' => self::assistView($assist), 'message' => $assist['status'] === 'read' ? 'Claude read the ID. Compare, then decide.' : $assist['error']],
            $assist['status'] === 'read' ? 200 : 422);
    }

    private static function assistView(?array $a): ?array
    {
        return $a ? [
            'status' => $a['status'], 'error' => $a['error'] ?? null, 'legible' => $a['legible'] ?? null,
            'compare' => $a['compare'] ?? [], 'concerns' => $a['concerns'] ?? '', 'by' => $a['by'] ?? '', 'model' => $a['model'] ?? '',
            'at' => \Carbon\Carbon::parse($a['at'])->timezone('Africa/Nairobi')->format('j M Y, H:i'),
        ] : null;
    }

    /** Every payment a person made or received (top-ups, sends, @name transfers both ways), quotes left out. */
    private static function paymentsOf(User $user): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\RampOrder::query()->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('recipient_user_id', $user->id))
            ->where('status', '!=', 'quoted');
    }

    /** One person's payments, from their point of view (table JSON). */
    public function activity(Request $request, User $user)
    {
        return Table::respond($request, self::paymentsOf($user)->latest('id'), function (\App\Models\RampOrder $o) use ($user) {
            $p = $o->present($user);

            return [
                'id' => $o->id,
                'type' => Table::pill($p['title'], $p['flow'] === 'in' ? 'success' : ($p['flow'] === 'out' ? 'info' : 'neutral')),
                'amount' => ($p['in'] ? 1 : -1) * ($p['in'] ? $o->amount : $o->total) / 100,
                'status' => Table::pill($p['state']['label'], $p['state']['tone']),
                'date' => $p['date'],
            ];
        }, [], ['date' => 'created_at', 'amount' => 'amount']);
    }

    /** Replace a person's roles (admins only). */
    public function roles(Request $request, User $user)
    {
        $data = $request->validate(['roles' => 'array', 'roles.*' => 'integer|exists:roles,id']);
        abort_if($user->id === $request->user()->id && ! \Spatie\Permission\Models\Role::whereIn('id', $data['roles'] ?? [])->whereIn('name', ['admin', 'super_admin'])->exists(), 422, 'You cannot remove your own admin role.');
        $user->syncRoles(\Spatie\Permission\Models\Role::whereIn('id', $data['roles'] ?? [])->get());

        return response()->json(['message' => "{$user->name}'s roles are updated."]);
    }

    /**
     * Invite a waiting-list user to start onboarding.
     * Sets onboarding_status = 'invited', records the inviter + timestamp.
     */
    public function invite(User $user)
    {
        // Guard: only users on the waiting list can be invited
        if ($user->onboarding_status !== 'waiting_list') {
            return back()->with('error', 'This user is not on the waiting list.');
        }

        // Guard: only an admin/super_admin can invite (belt-and-braces, the route already gates this)
        if (!auth()->user()->hasAnyRole(['admin', 'super_admin'])) {
            abort(403, 'Only administrators can invite users.');
        }

        $user->update([
            'onboarding_status' => 'invited',
            'invited_at'        => now(),
            'invited_by'        => auth()->id(),
        ]);

        return back()->with('success', "{$user->name} has been invited to onboarding.");
    }

    /**
     * Revoke an invite. Sends the user back to the waiting list.
     */
    public function uninvite(User $user)
    {
        if ($user->onboarding_status !== 'invited') {
            return back()->with('error', 'This user has not been invited.');
        }

        if (!auth()->user()->hasAnyRole(['admin', 'super_admin'])) {
            abort(403, 'Only administrators can revoke invites.');
        }

        $user->update([
            'onboarding_status' => 'waiting_list',
            'invited_at'        => null,
            'invited_by'        => null,
        ]);

        return back()->with('success', "{$user->name}'s invite has been revoked.");
    }

    /**
     * Soft-delete a user.
     */
    public function destroy(User $user)
    {
        if (!auth()->user()->hasAnyRole(['admin', 'super_admin'])) {
            abort(403, 'Only administrators can delete users.');
        }

        if ($user->id === auth()->id()) {
            return response()->json(['message' => 'You cannot remove your own account.'], 422);
        }

        $user->delete();

        return response()->json(['message' => "{$user->name} has been removed."]);
    }

    /**
     * Optional: Restore a soft-deleted user.
     */
    public function restore($id)
    {
        if (!auth()->user()->hasAnyRole(['admin', 'super_admin'])) {
            abort(403);
        }

        $user = User::withTrashed()->findOrFail($id);
        $user->restore();

        return back()->with('success', "{$user->name} has been restored.");
    }

    /*
    |--------------------------------------------------------------------------
    | WAITING LIST — focused actions
    |--------------------------------------------------------------------------
    */

    /**
     * Show only the users on the waiting list.
     * Used by the admin waiting-list page.
     */
    public function waitingList(Request $request)
    {
        $users = User::with(['roles', 'inviter'])
            ->where('onboarding_status', 'waiting_list')
            ->latest()
            ->paginate(20);

        return view('admin.waiting_list.index', compact('users'));
    }

    /**
     * Bulk-invite multiple users at once.
     * POST with user_ids[].
     */
    public function bulkInvite(Request $request)
    {
        $request->validate([
            'user_ids'   => 'required|array|min:1',
            'user_ids.*' => 'integer|exists:users,id',
        ]);

        if (!auth()->user()->hasAnyRole(['admin', 'super_admin'])) {
            abort(403);
        }

        $count = User::whereIn('id', $request->user_ids)
            ->where('onboarding_status', 'waiting_list')
            ->update([
                'onboarding_status' => 'invited',
                'invited_at'        => now(),
                'invited_by'        => auth()->id(),
            ]);

        return back()->with('success', "{$count} users invited to onboarding.");
    }

    /*
    |--------------------------------------------------------------------------
    | REVIEW — approve or reject after onboarding
    |--------------------------------------------------------------------------
    */

    /**
     * Approve a user who has completed their onboarding form.
     * Pivots them to their chosen lane + role.
     */
    public function approve(User $user)
    {
        if (!auth()->user()->hasAnyRole(['admin', 'super_admin'])) {
            abort(403);
        }

        if ($user->onboarding_status !== 'in_progress') {
            return back()->with('error', 'This user is not awaiting review.');
        }

        $intent = $user->intent;
        $role = match ($intent) {
            'merchant'   => 'merchant',
            'business'   => 'business',
            'techie'     => 'techie',
            'individual' => 'individual',
            default      => null,
        };

        if (!$role) {
            return back()->with('error', 'This user has not chosen a lane.');
        }

        $user->pivotTo($intent, $role);
        $user->update(['verified_by' => auth()->id()]);

        return back()->with('success', "{$user->name} is now active.");
    }

    /**
     * Reject a user's onboarding.
     */
    public function reject(Request $request, User $user)
    {
        if (!auth()->user()->hasAnyRole(['admin', 'super_admin'])) {
            abort(403);
        }

        $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $user->update([
            'onboarding_status' => 'rejected',
        ]);

        // Optional: store the reason if you add a column later
        // $user->update(['rejection_reason' => $request->reason]);

        return back()->with('success', "{$user->name}'s onboarding has been rejected.");
    }
}