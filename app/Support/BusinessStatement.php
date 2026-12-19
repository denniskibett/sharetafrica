<?php

namespace App\Support;

use App\Ledger\Money;
use App\Models\RampOrder;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Business statement (v2.32): every Business-tagged payment that went through in a date range, as CSV or PDF, for
 * an accountant: date, payee, what for, amount, the fee on its own column, Sharet's reference and the network's.
 */
final class BusinessStatement
{
    public static function range(?string $from, ?string $to): array
    {
        $tz = 'Africa/Nairobi';
        $from = $from ? Carbon::parse($from, $tz)->startOfDay() : now($tz)->startOfMonth();
        $to = $to ? Carbon::parse($to, $tz)->endOfDay() : now($tz)->endOfMonth();
        abort_if($to->lt($from) || $from->diffInDays($to) > 400, 422, 'Choose a range of up to 13 months.');

        return [$from, $to];
    }

    /** type:dest_key => the saved payee's name. */
    private static function names(User $user): array
    {
        return \App\Models\Payee::where('user_id', $user->id)->get(['type', 'dest_key', 'name'])->mapWithKeys(fn ($p) => [$p->type.':'.$p->dest_key => $p->name])->all();
    }

    /** $companyId: only payments for that business (the person must belong to it); null = every Business-tagged payment. */
    public static function rows(User $user, Carbon $from, Carbon $to, ?int $companyId = null): array
    {
        $map = self::names($user);
        $payees = Payees::map($user);

        return RampOrder::where('user_id', $user->id)->where('status', 'paid')->whereIn('destination_type', Payees::TYPES)
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])->orderBy('created_at')->get()
            ->filter(fn ($o) => ($e = Payees::effective($o, $payees))['tag'] === 'business' && ($companyId === null || (int) $e['for_company_id'] === $companyId))
            ->map(function (RampOrder $o) use ($map, $payees, $user) {
                $net = $o->networkReference();

                return ['date' => $o->created_at->timezone('Africa/Nairobi')->format('Y-m-d'),
                    'payee' => $map[$o->destination_type.':'.Payees::key($o->destination_type, (array) $o->destination)] ?? $o->recipient(),
                    'what_for' => Payees::effective($o, $payees)['category'] ?? '', 'for' => Payees::forLabel($user->id, Payees::effective($o, $payees)['for_company_id'])['name'] ?? '', 'amount' => Money::format($o->amount),
                    'fee' => Money::format((int) ($o->fee + $o->excise + $o->rounding)), 'total' => Money::format($o->total),
                    'sharet_ref' => $o->sharetReference(), 'network_ref' => $net['ref'] ?? '', 'network' => $net['network'] ?? ''];
            })->values()->all();
    }

    public static function csv(array $rows, string $name): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Payee', 'What for', 'Amount (KES)', 'Fee (KES)', 'Total (KES)', 'Sharet reference', 'M-PESA / bank reference']);
            foreach ($rows as $r) {
                fputcsv($out, [$r['date'], $r['payee'], $r['what_for'], str_replace(',', '', $r['amount']), str_replace(',', '', $r['fee']), str_replace(',', '', $r['total']), $r['sharet_ref'], $r['network_ref']]);
            }
            fclose($out);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function pdf(User $user, array $rows, Carbon $from, Carbon $to, string $name)
    {
        $sum = fn ($k) => Money::format((int) collect($rows)->sum(fn ($r) => Money::cents(str_replace(',', '', $r[$k]) ?: '0')));

        return Pdf::loadView('pdf.business-statement', ['user' => $user, 'rows' => $rows, 'from' => $from, 'to' => $to,
            'amount' => $sum('amount'), 'fee' => $sum('fee'), 'total' => $sum('total')])->setPaper('a4', 'landscape')->download($name.'.pdf');
    }
}
