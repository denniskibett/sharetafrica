<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Administration › Verifications: people whose automatic checks did not pass wait here for staff (approve or reject on
 * their page). The Unfreeze tab holds frozen accounts asking to unfreeze: staff compare the new selfie with the
 * verification selfie and approve or reject here (App\Support\Freeze).
 */
class VerificationsController extends Controller
{
    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['pending', 'rejected', 'approved', 'unfreeze'], true) ? $request->query('tab') : 'pending';
        $sample = new User(['name' => 'Jane Wanjiru']);
        view()->share('kycRules', [
            'overdue' => \App\Support\KycRules::overdue(), 'hours' => config('kyc.overdue_hours'),
            'reminders' => \App\Support\KycRules::remindersOn(), 'changed' => \App\Models\System::settings()->setting('kyc.reminders_changed'),
            'unverified' => ($u = \App\Support\KycRules::unverified())->count(), 'due' => $u->filter(fn ($p) => \App\Support\KycRules::dueReminder($p))->count(),
            'wording' => collect([1, 2, 3])->map(fn ($n) => \App\Support\KycRules::wording($sample, $n))->all(),
            'can_switch' => $request->user()->hasAnyRole(['admin', 'super_admin']),
        ]);
        $counts = User::whereNotNull('kyc_review')->selectRaw('kyc_review, count(*) n')->groupBy('kyc_review')->pluck('n', 'kyc_review')
            ->put('unfreeze', User::whereNotNull('frozen_at')->whereNotNull('unfreeze_requested_at')->count());
        if ($tab === 'unfreeze') {
            $people = User::whereNotNull('frozen_at')->whereNotNull('unfreeze_requested_at')->orderBy('unfreeze_requested_at')
                ->paginate(25)->withQueryString();

            return view('admin.verifications.index', compact('people', 'tab', 'counts'));
        }
        $people = User::where('kyc_review', $tab)->orderBy('updated_at', $tab === 'pending' ? 'asc' : 'desc')
            ->paginate(25, ['id', 'name', 'email', 'phone', 'kyc_level', 'kyc', 'kyc_submitted_at', 'updated_at'])->withQueryString();

        return view('admin.verifications.index', compact('people', 'tab', 'counts'));
    }

    /** Switch verification reminders on or off (admins; the wording is shown on the page first). Logged. */
    public function reminders(Request $request)
    {
        abort_unless($request->user()->hasAnyRole(['admin', 'super_admin']), 403);
        $data = $request->validate(['state' => 'required|in:on,off']);
        $system = \App\Models\System::settings();
        $settings = $system->settings ?? [];
        data_set($settings, 'kyc.reminders', $data['state'] === 'on');
        data_set($settings, 'kyc.reminders_changed', ['state' => $data['state'], 'by' => $request->user()->name, 'at' => now()->toIso8601String()]);
        $system->forceFill(['settings' => $settings])->save();
        \App\Security\Lockdown::log('verification reminders '.$data['state'], []);

        return back()->with('status', $data['state'] === 'on' ? 'Reminders are on: the first go out at 10:00.' : 'Reminders are off.');
    }

    /** Approve (unfreeze) or reject (stays frozen, the person sees the reason) a waiting unfreeze request. */
    public function unfreeze(Request $request, User $user)
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'reason' => 'required_if:decision,reject|nullable|string|max:300']);
        abort_unless($user->frozen_at && $user->unfreeze_requested_at, 404);
        \App\Support\Freeze::decide($user, $request->user(), $data['decision'], $data['reason'] ?? null);
        \App\Security\Lockdown::log('staff '.($data['decision'] === 'approve' ? 'approved' : 'rejected').' an unfreeze', ['user' => $user->id, 'staff' => $request->user()->id]);

        return redirect()->route('admin.verifications.index', ['tab' => 'unfreeze'])
            ->with('status', $data['decision'] === 'approve' ? $user->name.' is unfrozen.' : $user->name.' stays frozen.');
    }
}
