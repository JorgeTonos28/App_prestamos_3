<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommercialOwnerTransfer extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['base_revision' => 'integer'];
    }
}
