<?php

namespace App\Identity;

use RuntimeException;

class IdentityFailure extends RuntimeException
{
    public function __construct(public readonly bool $unavailable = false)
    {
        parent::__construct($unavailable ? 'Identity service unavailable.' : 'Identity validation failed.');
    }
}