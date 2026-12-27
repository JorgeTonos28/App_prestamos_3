<?php

namespace App\Identity;

enum RevocationResult: string
{
    case Acknowledged = 'revocation_acknowledged';
    case Failed = 'revocation_failed';
    case Unknown = 'revocation_unknown';
}
