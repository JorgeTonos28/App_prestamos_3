<?php

namespace App\Services;

use App\Models\Setting;

class SmsTariff
{
    public static function costPerCredit(): float
    {
        // The shared provider tariff is controlled by platform configuration.
        $value = config('tenancy.enabled')
            ? config('services.labsmobile.cost_per_credit_dop')
            : Setting::where('key', 'sms_cost_per_credit')->value('value');
        return max(0, (float) $value);
    }
}