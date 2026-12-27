<?php

namespace App\Commercial;

use RuntimeException;

class CommercialWriteDenied extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
