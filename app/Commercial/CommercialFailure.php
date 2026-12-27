<?php

namespace App\Commercial;

use RuntimeException;

class CommercialFailure extends RuntimeException
{
    public function __construct(public readonly string $reason = 'core_unavailable')
    {
        parent::__construct($reason);
    }
}
