<?php

use App\Http\Controllers\Auth\CaonaIdentityController;
use App\Http\Controllers\TenantInvitationController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth/caona')->name('identity.')->middleware('identity.response')->group(function () {
    Route::get('start/{intent}', [CaonaIdentityController::class, 'start'])
        ->whereIn('intent', ['login', 'register', 'recover', 'google', 'switch'])
        ->middleware('throttle:30,1')->block(30, 10)->name('start');
    Route::get('callback', [CaonaIdentityController::class, 'callback'])
        ->middleware('throttle:30,1')->block(30, 10)->name('callback');
    Route::get('complete', [CaonaIdentityController::class, 'complete'])->name('complete');
    Route::post('link', [CaonaIdentityController::class, 'link'])
        ->middleware('throttle:5,1')->block(30, 10)->name('link');
    Route::post('create', [CaonaIdentityController::class, 'create'])
        ->middleware('throttle:10,1')->block(30, 10)->name('create');
    Route::get('signed-out', [CaonaIdentityController::class, 'signedOut'])->name('signed-out');
});
Route::get('invitaciones/aceptar', [TenantInvitationController::class, 'landing'])->middleware('identity.response')->name('invitations.landing');
Route::post('invitaciones/continuar', [TenantInvitationController::class, 'stage'])
    ->middleware(['identity.response', 'throttle:30,1'])->block(30, 10)->name('invitations.stage');
Route::middleware(['auth', 'identity.session'])->group(function () {
    Route::get('invitaciones/revisar', [TenantInvitationController::class, 'review'])->name('invitations.review');
    Route::post('invitaciones/responder', [TenantInvitationController::class, 'respond'])
        ->middleware('throttle:20,1')->block(30, 10)->name('invitations.respond');
});
Route::middleware(['auth', 'identity.session', 'tenant', 'tenant.resource'])->group(function () {
    Route::post('cartera/invitaciones', [TenantInvitationController::class, 'create'])->name('invitations.store');
    Route::delete('cartera/invitaciones/{invitation}', [TenantInvitationController::class, 'revoke'])
        ->whereNumber('invitation')->name('invitations.revoke');
});
