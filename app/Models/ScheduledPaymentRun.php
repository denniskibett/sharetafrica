<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScheduledPaymentRun extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['run_date' => 'date:Y-m-d', 'next_attempt_at' => 'datetime', 'notified_at' => 'datetime'];

    public function schedule()
    {
        return $this->belongsTo(ScheduledPayment::class, 'scheduled_payment_id');
    }
}
