<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortfolioDataRecoveryRequest extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['approved_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime'];
    }
}
