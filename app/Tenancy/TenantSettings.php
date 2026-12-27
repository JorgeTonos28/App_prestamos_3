<?php

namespace App\Tenancy;

use App\Models\Setting;

class TenantSettings
{
    // Only portfolio-facing values may be serialized. Unknown historical keys stay private.
    private const KEYS = [
        'app_name', 'sidebar_logo_height', 'color_theme', 'butterfly_enabled', 'butterfly_color',
        'butterfly_interval_seconds', 'logo_path', 'dark_logo_path', 'favicon_path',
        'email_sender_name', 'email_sender_address', 'overdue_email_subject', 'overdue_email_body',
        'overdue_sms_enabled', 'overdue_sms_send_time', 'overdue_sms_start_day', 'overdue_sms_interval_days',
        'overdue_sms_body', 'sms_cost_currency',
        'global_late_fee_daily_amount', 'global_late_fee_grace_period', 'global_late_fee_cutoff_mode',
        'global_payment_accrual_mode', 'global_cutoff_cycle_mode', 'global_month_day_count_mode',
        'global_late_fee_trigger_type', 'global_late_fee_trigger_value', 'global_late_fee_day_type',
        'legal_fee_default_amount', 'legal_contract_template', 'legal_entry_fee_default',
        'legal_days_overdue_threshold', 'admin_notification_email', 'disable_payment_deletion',
    ];

    // Shared Inertia props contain only branding and operational defaults.
    private const SHARED_KEYS = [
        'app_name', 'sidebar_logo_height', 'color_theme', 'butterfly_enabled', 'butterfly_color',
        'butterfly_interval_seconds', 'logo_path', 'dark_logo_path', 'favicon_path',
        'global_late_fee_daily_amount', 'global_late_fee_grace_period', 'global_late_fee_cutoff_mode',
        'global_payment_accrual_mode', 'global_cutoff_cycle_mode', 'global_month_day_count_mode',
        'global_late_fee_trigger_type', 'global_late_fee_trigger_value', 'global_late_fee_day_type',
        'legal_fee_default_amount', 'legal_entry_fee_default', 'legal_days_overdue_threshold', 'disable_payment_deletion',
    ];

    public static function permits(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }

    public static function sharedValues(): array
    {
        if (!config('tenancy.enabled')) return self::publicValues();
        return Setting::whereIn('key', self::SHARED_KEYS)->pluck('value', 'key')->all();
    }

    public static function publicValues(): array
    {
        $query = Setting::query();
        if (config('tenancy.enabled')) $query->whereIn('key', self::KEYS);
        return $query->pluck('value', 'key')->all();
    }
}
