<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class IdentityAuditEvent extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit events are immutable.'));
        static::deleting(fn () => throw new LogicException('Audit events are immutable.'));
    }
}