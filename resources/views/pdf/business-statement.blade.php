<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
 body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #0A0A0C; }
 h1 { font-size: 18px; margin: 0 0 4px; } .m { color: #666; margin-bottom: 14px; }
 table { width: 100%; border-collapse: collapse; } th { text-align: left; background: #F2F2EE; padding: 5px; font-size: 9px; }
 td { padding: 5px; border-bottom: 1px solid #E6E6E1; } .r { text-align: right; } tfoot td { font-weight: bold; border-top: 2px solid #0A0A0C; }
</style></head><body>
 <h1>Sharet business statement</h1>
 <div class="m">{{ $user->name }} · {{ $from->format('j M Y') }} to {{ $to->format('j M Y') }} · Business payments that went through · KES</div>
 <table>
  <thead><tr><th>Date</th><th>Payee</th><th>What for</th><th class="r">Amount</th><th class="r">Fee</th><th class="r">Total</th><th>Sharet ref</th><th>M-PESA / bank ref</th></tr></thead>
  <tbody>
  @forelse ($rows as $r)
   <tr><td>{{ $r['date'] }}</td><td>{{ $r['payee'] }}</td><td>{{ $r['what_for'] }}</td><td class="r">{{ $r['amount'] }}</td><td class="r">{{ $r['fee'] }}</td><td class="r">{{ $r['total'] }}</td><td>{{ $r['sharet_ref'] }}</td><td>{{ $r['network_ref'] }}</td></tr>
  @empty
   <tr><td colspan="8">No business payments in this range.</td></tr>
  @endforelse
  </tbody>
  <tfoot><tr><td colspan="3">{{ count($rows) }} payments</td><td class="r">{{ $amount }}</td><td class="r">{{ $fee }}</td><td class="r">{{ $total }}</td><td colspan="2"></td></tr></tfoot>
 </table>
</body></html>
