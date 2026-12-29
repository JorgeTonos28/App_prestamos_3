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

    public static function actionsAvailable(): bool
    {
        if (!self::available() || config('commercial.enabled') !== true) return false;
        if (config('commercial.environment') === 'sandbox') return true;

        $key = config('commercial.live_action_key');
        return config('commercial.live_actions_enabled') === true
            && is_string($key) && strlen($key) >= 32
            && $key !== config('commercial.live_status_key')
            && $key !== config('commercial.status_key')
            && $key !== config('commercial.proof_key');
    }
}
