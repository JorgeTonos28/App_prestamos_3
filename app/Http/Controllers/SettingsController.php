<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Setting;
use App\Models\SmsNotification;
use App\Services\SmsDispatchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SettingsController extends Controller
{
    public function edit(Request $request, SmsDispatchService $smsDispatcher)
    {
        $settings = \App\Tenancy\TenantSettings::publicValues();
        $tabs = ['general', 'loans', 'legal', 'email', 'sms'];
        $activeTab = in_array($request->input('tab'), $tabs, true)
            ? $request->input('tab')
            : 'general';

        $smsToRules = ['nullable', 'date'];
        if ($request->filled('sms_from')) {
            $smsToRules[] = 'after_or_equal:sms_from';
        }

        $smsFilters = $request->validate([
            'sms_search' => ['nullable', 'string', 'max:150'],
            'sms_from' => ['nullable', 'date'],
            'sms_to' => $smsToRules,
            'sms_status' => ['nullable', 'in:pending,simulated,accepted,delivered,failed,unknown'],
            'sms_source' => ['nullable', 'in:manual,overdue'],
        ]);

        $providerConfigured = trim((string) config('services.labsmobile.username')) !== ''
            && trim((string) config('services.labsmobile.token')) !== '';

        // The SMS screen should always show a fresh balance when it is opened.
        // Failures are deliberately non-blocking: history/settings must remain usable.
        if ($activeTab === 'sms' && $providerConfigured) {
            $smsDispatcher->refreshBalanceCacheQuietly();
        }

        $creditRate = $providerConfigured
            ? $smsDispatcher->dominicanCreditRate()
            : 0.0;
        $costPerCreditDop = \App\Services\SmsTariff::costPerCredit();

        $smsQuery = SmsNotification::query()
            ->with([
                'client:id,first_name,last_name,client_code',
                'loan:id,code',
                'sentBy:id,name',
            ])
            ->latest('id');

        if (! empty($smsFilters['sms_from'])) {
            $smsQuery->whereDate('notification_date', '>=', $smsFilters['sms_from']);
        }

        if (! empty($smsFilters['sms_to'])) {
            $smsQuery->whereDate('notification_date', '<=', $smsFilters['sms_to']);
        }

        if (! empty($smsFilters['sms_status'])) {
            $smsQuery->where('status', $smsFilters['sms_status']);
        }

        if (! empty($smsFilters['sms_source'])) {
            $smsQuery->where('source', $smsFilters['sms_source']);
        }

        if (! empty($smsFilters['sms_search'])) {
            $search = trim($smsFilters['sms_search']);
            $smsQuery->where(function ($query) use ($search) {
                $query->where('phone', 'like', "%{$search}%")
                    ->orWhere('message', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhere('source', 'like', "%{$search}%")
                    ->orWhere('provider_subid', 'like', "%{$search}%")
                    ->orWhere('api_code', 'like', "%{$search}%")
                    ->orWhereHas('client', function ($clientQuery) use ($search) {
                        $clientQuery->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('client_code', 'like', "%{$search}%");
                    })
                    ->orWhereHas('loan', fn ($loanQuery) => $loanQuery->where('code', 'like', "%{$search}%"))
                    ->orWhereHas('sentBy', fn ($userQuery) => $userQuery->where('name', 'like', "%{$search}%"));
            });
        }

        $totalSegments = (int) (clone $smsQuery)->sum('segment_count');
        $billableSegments = (int) (clone $smsQuery)
            ->whereNotNull('sent_at')
            ->where('status', '!=', 'simulated')
            ->sum('segment_count');
        $calculatedCredits = $creditRate > 0
            ? round($billableSegments * $creditRate, 4)
            : (float) (clone $smsQuery)->sum('credits_used');

        $smsSummary = [
            'total' => (clone $smsQuery)->count(),
            'sms_count' => $totalSegments,
            'successful' => (clone $smsQuery)->whereIn('status', ['simulated', 'accepted', 'delivered'])->count(),
            'delivered' => (clone $smsQuery)->where('status', 'delivered')->count(),
            'failed' => (clone $smsQuery)->where('status', 'failed')->count(),
            'credits_used' => $calculatedCredits,
            'estimated_cost' => round($calculatedCredits * $costPerCreditDop, 4),
            'currency' => 'DOP',
        ];

        $smsHistory = $smsQuery->paginate(15)->withQueryString();
        $smsHistory->getCollection()->transform(function (SmsNotification $notification) use ($creditRate, $costPerCreditDop) {
            $isBillable = $notification->sent_at !== null && $notification->status !== 'simulated';
            $displayCredits = $isBillable && $creditRate > 0
                ? round($notification->segment_count * $creditRate, 4)
                : ($isBillable ? (float) $notification->credits_used : 0.0);

            $notification->setAttribute('display_credits', $displayCredits);
            $notification->setAttribute('display_cost_dop', round($displayCredits * $costPerCreditDop, 4));
            $notification->setAttribute('sms_count', (int) $notification->segment_count);
            foreach (\App\Services\SmsDeliveryPresentation::values($notification->status, $notification->delivery_details ?? []) as $key => $value) {
                $notification->setAttribute($key, $value);
            }

            return $notification;
        });

        $ackUrl = trim((string) config('services.labsmobile.ack_url'));
        $webhookToken = trim((string) config('services.labsmobile.webhook_token'));

        return Inertia::render('Settings/Edit', [
            'settings' => [
                ...$settings,
                ...(config('tenancy.enabled') ? ['email_sender_address' => config('mail.from.address')] : []),
                'sms_cost_currency' => 'DOP',
            ],
            'activeTab' => $activeTab,
            'platformManagedSender' => (bool) config('tenancy.enabled'),
            'clients' => Client::query()
                ->whereNotNull('phone')
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(['id', 'client_code', 'first_name', 'last_name', 'phone', 'status']),
            'smsHistory' => $smsHistory,
            'smsFilters' => [
                'sms_search' => $smsFilters['sms_search'] ?? '',
                'sms_from' => $smsFilters['sms_from'] ?? '',
                'sms_to' => $smsFilters['sms_to'] ?? '',
                'sms_status' => $smsFilters['sms_status'] ?? '',
                'sms_source' => $smsFilters['sms_source'] ?? '',
            ],
            'smsSummary' => $smsSummary,
            'smsProvider' => [
                'enabled' => (bool) config('services.labsmobile.enabled', false),
                'configured' => $providerConfigured,
                'test_mode' => (bool) config('services.labsmobile.test_mode', true),
                'balance_visible' => !config('tenancy.enabled'),
                'balance' => config('tenancy.enabled') ? null : Cache::get(app(\App\Tenancy\TenantContext::class)->cacheKey('labsmobile.balance')),
                'credit_rate' => $creditRate,
                'cost_per_credit_dop' => $costPerCreditDop,
                'ack_configured' => $ackUrl !== '' && $webhookToken !== '',
                'ack_https' => str_starts_with(strtolower($ackUrl), 'https://'),
            ],
        ]);
    }

    public function update(Request $request)
    {
        if (config('tenancy.enabled')) {
            foreach ($request->keys() as $key) {
                abort_if($key === 'email_sender_address', 422, 'El remitente se administra en la plataforma.');
                abort_if(str_starts_with($key, 'sms_cost_') || str_starts_with($key, 'labsmobile_')
                    || str_starts_with($key, 'provider_'), 422, 'Parámetro de plataforma no editable.');
            }
        }
        $validated = $request->validate([
            'app_name' => 'nullable|string|max:255',
            'logo' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:1024',
            'dark_logo' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:1024',
            'favicon' => 'nullable|image|mimes:ico,png|max:512',
            'email_sender_name' => 'nullable|string|max:255',
            'email_sender_address' => 'nullable|email|max:255',
            'overdue_email_subject' => 'nullable|string|max:255',
            'overdue_email_body' => 'nullable|string',
            'overdue_sms_enabled' => 'nullable|boolean',
            'overdue_sms_send_time' => 'nullable|date_format:H:i',
            'overdue_sms_start_day' => 'nullable|integer|min:1|max:365',
            'overdue_sms_interval_days' => 'nullable|integer|min:1|max:365',
            'overdue_sms_body' => 'nullable|string|max:1000',
            'sidebar_logo_height' => 'nullable|integer|min:20|max:120',
            'color_theme' => 'nullable|in:default,carolina,pinky',
            'butterfly_enabled' => 'nullable|boolean',
            'butterfly_color' => 'nullable|in:rose,violet,sunset',
            'butterfly_interval_seconds' => 'nullable|integer|min:10|max:120',
            'global_late_fee_daily_amount' => 'nullable|numeric|min:0',
            'global_late_fee_grace_period' => 'nullable|integer|min:0',
            'global_late_fee_cutoff_mode' => 'nullable|in:dynamic_payment,fixed_cutoff',
            'global_payment_accrual_mode' => 'nullable|in:realtime,cutoff_only',
            'global_cutoff_cycle_mode' => 'nullable|in:calendar,fixed_dates',
            'global_month_day_count_mode' => 'nullable|in:exact,thirty',
            'global_late_fee_trigger_value' => 'nullable|integer|min:0',
            'global_late_fee_day_type' => 'nullable|in:business,calendar',
            'legal_fee_default_amount' => 'nullable|numeric|min:0',
            'legal_contract_template' => 'nullable|string',
            'legal_entry_fee_default' => 'nullable|numeric|min:0',
            'legal_days_overdue_threshold' => 'nullable|integer|min:0',
            'admin_notification_email' => 'nullable|email|max:255',
            'disable_payment_deletion' => 'nullable|boolean',
        ]);

        if ($request->has('app_name')) {
            Setting::updateOrCreate(['key' => 'app_name'], ['value' => $validated['app_name']]);
        }

        if ($request->has('sidebar_logo_height')) {
            Setting::updateOrCreate(['key' => 'sidebar_logo_height'], ['value' => $request->input('sidebar_logo_height')]);
        }

        if ($request->has('color_theme')) {
            $normalizedTheme = ($validated['color_theme'] ?? 'default') === 'pinky'
                ? 'carolina'
                : ($validated['color_theme'] ?? 'default');

            Setting::updateOrCreate(['key' => 'color_theme'], ['value' => $normalizedTheme]);
        }

        if ($request->has('butterfly_enabled')) {
            Setting::updateOrCreate(['key' => 'butterfly_enabled'], ['value' => $request->boolean('butterfly_enabled') ? '1' : '0']);
        }

        if ($request->has('butterfly_color')) {
            Setting::updateOrCreate(['key' => 'butterfly_color'], ['value' => $validated['butterfly_color']]);
        }

        if ($request->has('butterfly_interval_seconds')) {
            Setting::updateOrCreate(['key' => 'butterfly_interval_seconds'], ['value' => (string) $validated['butterfly_interval_seconds']]);
        }

        $emailKeys = ['email_sender_name', 'email_sender_address', 'overdue_email_subject', 'overdue_email_body'];
        foreach ($emailKeys as $key) {
            if ($request->has($key)) {
                Setting::updateOrCreate(['key' => $key], ['value' => $validated[$key]]);
            }
        }

        if ($request->has('overdue_sms_enabled')) {
            Setting::updateOrCreate(['key' => 'overdue_sms_enabled'], ['value' => $request->boolean('overdue_sms_enabled') ? '1' : '0']);
        }

        $smsKeys = [
            'overdue_sms_send_time',
            'overdue_sms_start_day',
            'overdue_sms_interval_days',
            'overdue_sms_body',
        ];
        foreach ($smsKeys as $key) {
            if ($request->has($key)) {
                Setting::updateOrCreate(['key' => $key], ['value' => (string) $validated[$key]]);
            }
        }
        Setting::updateOrCreate(['key' => 'sms_cost_currency'], ['value' => 'DOP']);

        if ($request->has('global_late_fee_daily_amount')) {
            Setting::updateOrCreate(['key' => 'global_late_fee_daily_amount'], ['value' => $validated['global_late_fee_daily_amount']]);
        }

        if ($request->has('global_late_fee_grace_period')) {
            Setting::updateOrCreate(['key' => 'global_late_fee_grace_period'], ['value' => $validated['global_late_fee_grace_period']]);
        }

        if ($request->has('global_late_fee_cutoff_mode')) {
            Setting::updateOrCreate(['key' => 'global_late_fee_cutoff_mode'], ['value' => $validated['global_late_fee_cutoff_mode']]);
        }

        if ($request->has('global_payment_accrual_mode')) {
            Setting::updateOrCreate(['key' => 'global_payment_accrual_mode'], ['value' => $validated['global_payment_accrual_mode']]);
        }

        if ($request->has('global_cutoff_cycle_mode')) {
            Setting::updateOrCreate(['key' => 'global_cutoff_cycle_mode'], ['value' => $validated['global_cutoff_cycle_mode']]);
        }

        if ($request->has('global_month_day_count_mode')) {
            Setting::updateOrCreate(['key' => 'global_month_day_count_mode'], ['value' => $validated['global_month_day_count_mode']]);
        }

        Setting::updateOrCreate(['key' => 'global_late_fee_trigger_type'], ['value' => 'installments']);

        if ($request->has('global_late_fee_trigger_value')) {
            Setting::updateOrCreate(['key' => 'global_late_fee_trigger_value'], ['value' => $validated['global_late_fee_trigger_value']]);
        }

        if ($request->has('global_late_fee_day_type')) {
            Setting::updateOrCreate(['key' => 'global_late_fee_day_type'], ['value' => $validated['global_late_fee_day_type']]);
        }

        if ($request->has('legal_fee_default_amount')) {
            Setting::updateOrCreate(['key' => 'legal_fee_default_amount'], ['value' => $validated['legal_fee_default_amount']]);
        }

        if ($request->has('legal_contract_template')) {
            Setting::updateOrCreate(['key' => 'legal_contract_template'], ['value' => $validated['legal_contract_template']]);
        }

        if ($request->has('legal_entry_fee_default')) {
            Setting::updateOrCreate(['key' => 'legal_entry_fee_default'], ['value' => $validated['legal_entry_fee_default']]);
        }

        if ($request->has('legal_days_overdue_threshold')) {
            Setting::updateOrCreate(['key' => 'legal_days_overdue_threshold'], ['value' => $validated['legal_days_overdue_threshold']]);
        }

        if ($request->has('admin_notification_email')) {
            Setting::updateOrCreate(['key' => 'admin_notification_email'], ['value' => $validated['admin_notification_email']]);
        }

        if ($request->has('disable_payment_deletion')) {
            Setting::updateOrCreate(['key' => 'disable_payment_deletion'], ['value' => $request->boolean('disable_payment_deletion') ? '1' : '0']);
        }

        if ($request->hasFile('logo')) {
            $path = \App\Tenancy\TenantFiles::store($request->file('logo'));
            Setting::updateOrCreate(['key' => 'logo_path'], ['value' => $path]);
        }

        if ($request->hasFile('dark_logo')) {
            $path = \App\Tenancy\TenantFiles::store($request->file('dark_logo'));
            Setting::updateOrCreate(['key' => 'dark_logo_path'], ['value' => $path]);
        }

        if ($request->hasFile('favicon')) {
            $path = \App\Tenancy\TenantFiles::store($request->file('favicon'));
            Setting::updateOrCreate(['key' => 'favicon_path'], ['value' => $path]);
        }

        return redirect()->back()->with('success', 'Configuración actualizada correctamente.');
    }
}
