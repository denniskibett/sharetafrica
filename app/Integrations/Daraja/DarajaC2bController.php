<?php

namespace App\Integrations\Daraja;

use App\Integrations\RailResult;
use App\Integrations\Rails;
use App\Ramp\MoneyIn;
use App\Ramp\RampOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Money paid straight to Sharet's paybill from the M-PESA menu (C2B), posted by Safaricom once its URLs are registered
 * (php artisan mpesa:c2b-register). The secret path segment is the guard. Every payment is registered with who paid:
 * its account number names a Sharet account (phone, Sharet ID, @name) → that wallet; otherwise it is booked into the
 * paybill and suspense and waits for staff (MoneyIn). While C2B is paused (Payment rails), nothing is credited
 * automatically: every payment waits for staff, so no money is ever lost or spendable unchecked.
 */
class DarajaC2bController
{
    public function validation(string $token): JsonResponse
    {
        abort_unless(hash_equals(DarajaRail::callbackToken(), $token), 404);

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function confirmation(Request $request, string $token, RampOrders $orders, MoneyIn $in): JsonResponse
    {
        abort_unless(hash_equals(DarajaRail::callbackToken(), $token), 404);
        $id = trim((string) $request->input('TransID'));
        $cents = (int) round(((float) $request->input('TransAmount')) * 100);
        if ($id === '' || $cents <= 0) {
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        }
        $name = trim(implode(' ', array_filter([$request->input('FirstName'), $request->input('MiddleName'), $request->input('LastName')])));
        $ref = (string) $request->input('BillRefNumber');
        $user = Rails::c2bOn() ? MoneyIn::match($ref) : null;

        if ($user) {
            $orders->creditPaybill($user, ['id' => 'c2b:'.$id, 'amount' => (string) $request->input('TransAmount'), 'phone_number' => (string) $request->input('MSISDN'),
                'narration' => $name], RailResult::succeeded($id, 'c2b:'.$id, 0, 'M-PESA'), 'daraja', "Paid to Sharet's paybill from M-PESA");
        } else {
            $in->unmatched('daraja', 'c2b:'.$id, $cents, ['receipt' => $id, 'payer' => trim($name.' '.$request->input('MSISDN')), 'account_reference' => $ref,
                'why' => Rails::c2bOn() ? 'Account number "'.mb_substr($ref, 0, 40).'" names no Sharet account' : 'Direct payments to the paybill are paused',
                'raw' => $request->all()]);
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
