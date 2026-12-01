<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Which partner moves one kind of payment (System › Payment rails). Changed only through an approved RailRouteChange. */
class RailRoute extends Model
{
    /** movement => [label, what it covers]. Grouped on Payment rails by GROUPS. */
    public const MOVEMENTS = [
        'collect' => ['Personal money in', 'Top-ups and payments collected into personal wallets (M-PESA prompt)'],
        'collect_business' => ['Business money in', 'Shop sales, payment links and API payment requests into business wallets'],
        'payout_phone' => ['Personal money out · to a phone', 'Sends, withdrawals and refunds to mobile money (B2C)'],
        'payout_b2b' => ['Personal money out · to a paybill or till', 'Bills and merchants (B2B)'],
        'payout_bank' => ['Personal money out · to a bank', 'Through the bank’s paybill'],
        'settlement' => ['Business money out', 'Settlements, batches and API payouts from business wallets: phones, paybills, tills, banks'],
    ];

    /** How Payment rails shows them: personal wallets and business wallets, each with money in and money out. */
    public const GROUPS = [
        'Personal wallets' => ['collect', 'payout_phone', 'payout_b2b', 'payout_bank'],
        'Business wallets' => ['collect_business', 'settlement'],
    ];

    /** Rails staff can choose. The simulator never moves real money. */
    public const RAILS = ['daraja' => 'M-PESA paybill', 'cloud9' => 'Cloud9', 'simulator' => 'Simulator (test only)'];

    public const AUDIENCES = ['named' => 'Test list only', 'everyone' => 'Everyone'];

    protected $guarded = ['id'];

    protected $casts = ['approved_at' => 'datetime'];

    /** The route for one kind of payment, or null (then config/rails.php decides). */
    public static function for(string $movement): ?self
    {
        try {
            return self::where('movement', $movement)->first();
        } catch (\Illuminate\Database\QueryException) {
            return null; // before migrations run
        }
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
