<?php

namespace App\Tenancy;

class TenantCapabilities
{
    private const ROLES = [
        'owner' => ['*'],
        'admin' => [
            'dashboard.view', 'clients.view', 'clients.create', 'clients.edit', 'clients.delete',
            'loans.view', 'loans.create', 'loans.cancel', 'loans.archive', 'loans.calculate',
            'payments.record', 'payments.reverse', 'adjustments.manage', 'legal.charge',
            'loans.consolidate', 'legal.configure',
            'exports.download', 'settings.view', 'settings.edit', 'sms.send', 'assets.view', 'profile.self',
        ],
        'operator' => [
            'dashboard.view', 'clients.view', 'clients.create', 'clients.edit',
            'loans.view', 'loans.create', 'loans.calculate', 'payments.record',
            'exports.download', 'sms.send', 'assets.view', 'profile.self',
        ],
        'reader' => [
            'dashboard.view', 'clients.view', 'loans.view', 'loans.calculate',
            'exports.download', 'assets.view', 'profile.self',
        ],
    ];

    private const ROUTES = [
        'dashboard' => 'dashboard.view',
        'clients.index' => 'clients.view', 'clients.show' => 'clients.view',
        'clients.create' => 'clients.create', 'clients.store' => 'clients.create',
        'clients.edit' => 'clients.edit', 'clients.update' => 'clients.edit',
        'clients.status' => 'clients.edit', 'clients.destroy' => 'clients.delete',
        'loans.index' => 'loans.view', 'loans.show' => 'loans.view', 'loans.legal' => 'loans.view',
        'loans.create' => 'loans.create', 'loans.store' => 'loans.create',
        'loans.calculate-amortization' => 'loans.calculate', 'loans.calculate-installment' => 'loans.calculate',
        'loans.payments.store' => 'payments.record', 'loans.payments.destroy' => 'payments.reverse',
        'loans.cancel' => 'loans.cancel', 'loans.archive' => 'loans.archive',
        'loans.adjustments.open' => 'adjustments.manage', 'loans.adjustments.close' => 'adjustments.manage',
        'loans.legal-fees.store' => 'legal.charge',
        'loans.legal-contract' => 'exports.download', 'loans.legal-summary' => 'exports.download',
        'settings.edit' => 'settings.view', 'settings.sms' => 'settings.view', 'settings.update' => 'settings.edit',
        'settings.sms.balance' => 'platform.sms.balance', 'sms.send' => 'sms.send',
        'tenants.members' => 'members.view', 'tenants.members.update' => 'members.manage',
        'invitations.store' => 'members.manage', 'invitations.revoke' => 'members.manage',
        'tenant.assets.show' => 'assets.view',
        'profile.edit' => 'profile.self', 'profile.update' => 'profile.self', 'profile.destroy' => 'profile.self',
        'portfolio.recovery.request' => 'commercial.manage', 'portfolio.recovery.download' => 'commercial.manage',
        'portfolio.status' => 'profile.self', 'portfolio.reconciliation.confirm' => 'commercial.manage',
        'history.index' => 'loans.view', 'history.show' => 'loans.view', 'history.export' => 'exports.download',
        'history.contract' => 'exports.download',
        'commercial.index' => 'commercial.view', 'commercial.bind' => 'commercial.manage',
        'commercial.checkout' => 'commercial.manage', 'commercial.return' => 'commercial.view',
        'commercial.portal' => 'commercial.manage', 'commercial.transfer' => 'commercial.manage',
        'commercial.reconcile' => 'commercial.manage',
    ];

    public static function forRoute(?string $route): ?string
    {
        return self::ROUTES[$route ?? ''] ?? null;
    }

    public static function allows(string $role, string $capability): bool
    {
        if (!in_array($capability, [...array_values(self::ROUTES), 'loans.consolidate', 'legal.configure'], true)) return false;
        // Platform operations are never granted by a portfolio role, including owner.
        if (str_starts_with($capability, 'platform.')) return false;
        $permissions = self::ROLES[$role] ?? [];
        return in_array('*', $permissions, true) || in_array($capability, $permissions, true);
    }
}
