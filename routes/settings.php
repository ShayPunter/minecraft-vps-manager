<?php

use App\Http\Controllers\Settings\EmailChangeController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Models\EmailChange;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

// Where password managers send people to change a password (#6767).
Route::redirect('.well-known/change-password', '/settings/security');

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    // A new email address and deleting the account ask for the password, so they share the
    // password form's limit (#7182).
    Route::patch('settings/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:password-change')
        ->name('profile.update');
    // The link sent to a new email address (#7179).
    Route::get('settings/profile/new-email/{token}', [EmailChangeController::class, 'confirm'])
        ->where('token', EmailChange::TOKEN_PATTERN)
        ->name('email-change.confirm');
    Route::delete('settings/profile/new-email', [EmailChangeController::class, 'destroy'])
        ->name('email-change.destroy');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])
        ->middleware('throttle:password-change')
        ->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:password-change')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');
});
