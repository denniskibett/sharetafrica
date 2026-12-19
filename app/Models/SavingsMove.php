<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SavingsMove extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer'];
}
