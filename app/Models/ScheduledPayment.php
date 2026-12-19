<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One scheduled payment (App\Schedules\Schedules). */
class ScheduledPayment extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['destination' => 'array', 'amount' => 'integer', 'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'notified_for' => 'date:Y-m-d',
        'next_run_at' => 'datetime', 'pin_approved_at' => 'datetime', 'pause_notified_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function payee()
    {
        return $this->belongsTo(Payee::class);
    }

    public function runs()
    {
        return $this->hasMany(ScheduledPaymentRun::class);
    }
}
