<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One SMS or email: triggered → accepted by the provider → delivered (App\Support\MessageTracking). */
class MessageLog extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['meta' => 'array', 'triggered_at' => 'datetime', 'accepted_at' => 'datetime', 'delivered_at' => 'datetime', 'last_checked_at' => 'datetime'];

    /** Seconds from trigger to delivery, or null. */
    public function took(): ?int
    {
        return $this->triggered_at && $this->delivered_at ? $this->triggered_at->diffInSeconds($this->delivered_at) : null;
    }
}
