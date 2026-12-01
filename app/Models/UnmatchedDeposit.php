<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Money in that waits for staff to say whose it is (App\Ramp\MoneyIn). */
class UnmatchedDeposit extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['raw' => 'array', 'placed_at' => 'datetime', 'placed_meta' => 'array'];
}
