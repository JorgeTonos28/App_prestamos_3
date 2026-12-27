<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformOperator extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
