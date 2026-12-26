<?php

use App\Http\Controllers\Auth\CaonaIdentityController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth/caona')->name('identity.')->group(function () {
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