<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class CommercialEvent extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Commercial events are immutable.'));
        static::deleting(fn () => throw new LogicException('Commercial events are immutable.'));
    }

    protected function casts(): array
    {
        return ['details' => 'array'];
    }
}
