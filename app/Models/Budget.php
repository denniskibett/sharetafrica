<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Budget extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer', 'categories' => 'array', 'notified' => 'array', 'round_ups' => 'boolean', 'last_reminded_at' => 'datetime'];
}
