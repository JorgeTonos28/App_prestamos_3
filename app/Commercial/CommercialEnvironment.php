<?php

namespace App\Commercial;

class CommercialEnvironment
{
    public static function available(): bool
    {
        $environment = config('commercial.environment');
        return $environment === 'sandbox' || ($environment === 'live'
            && config('commercial.live_status_enabled') === true
            && app()->environment('production', 'testing')
            && config('commercial.app') === 'presto'
            && is_string(config('commercial.live_status_key')) && strlen(config('commercial.live_status_key')) >= 32
            && config('commercial.live_status_key') !== config('commercial.status_key')
            && config('commercial.live_status_key') !== config('commercial.proof_key'));
    }

    public static function value(): string
    {
        if (!self::available()) throw new CommercialFailure('commercial_disabled');
        return config('commercial.environment');
    }
}
