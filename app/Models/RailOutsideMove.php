<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Money moved between rails outside Sharet: logged and flagged, never in the ledger (see the migration). */
class RailOutsideMove extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['meta' => 'array'];

    /** What moves outside Sharet changed a rail account by (cents): in, less out and the charge it cost. */
    public static function net(string $code): int
    {
        return (int) self::where('to_account', $code)->sum('amount')
            - (int) self::where('from_account', $code)->selectRaw('COALESCE(SUM(amount + charge), 0) as t')->value('t');
    }
}
