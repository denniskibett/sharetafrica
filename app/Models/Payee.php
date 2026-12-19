<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One person's saved payee (App\Support\Payees). */
class Payee extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['destination' => 'array', 'pinned' => 'boolean', 'last_paid_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
