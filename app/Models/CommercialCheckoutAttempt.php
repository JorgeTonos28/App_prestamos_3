<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommercialCheckoutAttempt extends Model
{
    protected $guarded = [];
    protected $hidden = ['idempotency_key'];

    protected function casts(): array
    {
        return ['owner_revision' => 'integer'];
    }
}
