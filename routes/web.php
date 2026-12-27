<?php

use App\Http\Controllers\ClientController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LabsMobileWebhookController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SmsController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('login');
});

Route::get('/webhooks/labsmobile/delivery', [LabsMobileWebhookController::class, 'delivery'])
    ->name('webhooks.labsmobile.delivery');

Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['auth', 'identity.session', 'tenant', 'tenant.resource', 'commercial.access', 'verified'])->name('dashboard');

Route::middleware(['auth', 'identity.session', 'tenant', 'tenant.resource', 'commercial.access'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::resource('clients', ClientController::class);
    Route::patch('/clients/{client}/status', [ClientController::class, 'updateStatus'])->name('clients.status');
    Route::post('/loans/calculate-amortization', [LoanController::class, 'calculateAmortization'])->name('loans.calculate-amortization');
    Route::post('/loans/calculate-installment', [LoanController::class, 'calculateInstallment'])->name('loans.calculate-installment');
    Route::get('/loans/legal', [LoanController::class, 'legalIndex'])->name('loans.legal');
    Route::resource('loans', LoanController::class)->only(['index', 'create', 'store', 'show']);
    Route::post('/loans/{loan}/payments', [PaymentController::class, 'store'])->name('loans.payments.store');
    Route::delete('/loans/{loan}/payments/{payment}', [PaymentController::class, 'destroy'])->name('loans.payments.destroy');
    Route::post('/loans/{loan}/cancel', [LoanController::class, 'cancel'])->name('loans.cancel');
    Route::post('/loans/{loan}/adjustments/open', [LoanController::class, 'openAdjustment'])->name('loans.adjustments.open');
    Route::post('/loans/{loan}/adjustments/close', [LoanController::class, 'closeAdjustment'])->name('loans.adjustments.close');
    Route::post('/loans/archive', [LoanController::class, 'archive'])->name('loans.archive');
    Route::post('/loans/{loan}/legal-fees', [LoanController::class, 'addLegalFee'])->name('loans.legal-fees.store');
    Route::get('/loans/{loan}/legal-contract', [LoanController::class, 'downloadLegalContract'])->name('loans.legal-contract');
    Route::get('/loans/{loan}/legal-summary', [LoanController::class, 'legalSummary'])->name('loans.legal-summary');

    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::get('/settings/sms', fn () => redirect()->route('settings.edit', ['tab' => 'sms']))->name('settings.sms');
    Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('/sms/send', [SmsController::class, 'store'])->name('sms.send');
    Route::post('/settings/sms/balance', [SmsController::class, 'refreshBalance'])->name('settings.sms.balance');
});

require __DIR__.'/auth.php';

Route::middleware(['auth', 'identity.session'])->group(function () {
    Route::get('/carteras', [\App\Http\Controllers\TenantController::class, 'index'])->name('tenants.index');
    Route::post('/carteras', [\App\Http\Controllers\TenantController::class, 'store'])->name('tenants.store');
    Route::post('/carteras/{publicId}/seleccionar', [\App\Http\Controllers\TenantController::class, 'select'])->name('tenants.select');
});
Route::middleware(['auth', 'identity.session', 'tenant', 'tenant.resource'])->group(function () {
    Route::get('/cartera/miembros', [\App\Http\Controllers\TenantController::class, 'members'])->name('tenants.members');
    Route::put('/cartera/miembros/{user}', [\App\Http\Controllers\TenantController::class, 'updateMember'])->name('tenants.members.update');
});
Route::get('/cartera/archivos/{name}', [\App\Http\Controllers\TenantAssetController::class, 'show'])->middleware(['auth', 'identity.session', 'tenant', 'tenant.resource', 'commercial.access'])->name('tenant.assets.show');

Route::middleware(['auth', 'identity.session', 'tenant', 'tenant.resource'])->group(function () {
    Route::get('/cartera/membresia', [\App\Http\Controllers\CommercialController::class, 'index'])->name('commercial.index');
    Route::post('/cartera/membresia/vincular', [\App\Http\Controllers\CommercialController::class, 'bind'])->name('commercial.bind');
    Route::post('/cartera/membresia/contratar', [\App\Http\Controllers\CommercialController::class, 'checkout'])->name('commercial.checkout');
    Route::post('/cartera/membresia/portal', [\App\Http\Controllers\CommercialController::class, 'portal'])->name('commercial.portal');
    Route::post('/cartera/membresia/transferir', [\App\Http\Controllers\CommercialController::class, 'transfer'])->name('commercial.transfer');
    Route::post('/cartera/membresia/conciliar', [\App\Http\Controllers\CommercialController::class, 'reconcile'])->name('commercial.reconcile');
});
Route::post('/administracion/recuperaciones/{id}/aprobar', [\App\Http\Controllers\PortfolioDataRecoveryController::class, 'approve'])
    ->middleware(['auth', 'identity.session', 'throttle:10,1'])->whereUlid('id')->name('platform.recovery.approve');
Route::get('/administracion/comercial', [\App\Http\Controllers\PlatformCommercialController::class, 'index'])
    ->middleware(['auth', 'identity.session'])->name('platform.commercial');
Route::post('/administracion/comercial/{tenant}/conciliar', [\App\Http\Controllers\PlatformCommercialController::class, 'reconcile'])
    ->middleware(['auth', 'identity.session', 'throttle:10,1'])->name('platform.commercial.reconcile');

Route::middleware(['auth', 'identity.session', 'tenant', 'tenant.resource'])->group(function () {
    Route::post('/cartera/recuperacion', [\App\Http\Controllers\PortfolioDataRecoveryController::class, 'request'])
        ->middleware('throttle:5,1')->name('portfolio.recovery.request');
    Route::post('/cartera/recuperacion/{id}/descargar', [\App\Http\Controllers\PortfolioDataRecoveryController::class, 'download'])
        ->whereUlid('id')->name('portfolio.recovery.download');
    Route::get('/cartera/estado', [\App\Http\Controllers\PortfolioStatusController::class, 'show'])->name('portfolio.status');
    Route::post('/cartera/conciliacion/confirmar', [\App\Http\Controllers\PortfolioStatusController::class, 'confirm'])->name('portfolio.reconciliation.confirm');
    Route::get('/historial/{kind}/exportar', [\App\Http\Controllers\PortfolioHistoryController::class, 'export'])->name('history.export');
    Route::get('/historial/contratos/{id}', [\App\Http\Controllers\PortfolioHistoryController::class, 'contract'])->whereNumber('id')->name('history.contract');
    Route::get('/historial/{kind}/{id}', [\App\Http\Controllers\PortfolioHistoryController::class, 'show'])->whereNumber('id')->name('history.show');
    Route::get('/historial/{kind}', [\App\Http\Controllers\PortfolioHistoryController::class, 'index'])->name('history.index');
});
