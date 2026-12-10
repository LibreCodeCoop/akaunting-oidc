<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Oidc\Http\Controllers\AdminController;
use Modules\Oidc\Http\Controllers\LoginController;
use Modules\Oidc\Http\Middleware\RequireAdministrator;

Route::prefix('oidc')->name('oidc.')->group(function (): void {
    Route::middleware(['web', 'throttle:20,1'])->group(function (): void {
        Route::get('login/{slug}', [LoginController::class, 'begin'])->name('login');
        Route::get('callback/{slug}', [LoginController::class, 'callback'])->name('callback');
        Route::post('logout', [LoginController::class, 'logout'])->name('logout');
        Route::get('logged-out', [LoginController::class, 'loggedOut'])->name('logged-out');
    });
    // No web session and no CSRF token: the signed logout JWT is the proof.
    Route::post('backchannel/{slug}', [LoginController::class, 'backchannel'])
        ->middleware('throttle:60,1')->name('backchannel');

    Route::prefix('admin')->name('admin.')->middleware(['web', RequireAdministrator::class, 'throttle:30,1'])
        ->group(function (): void {
            Route::get('/', [AdminController::class, 'index'])->name('index');
            Route::post('/', [AdminController::class, 'create'])->name('create');
            Route::get('{slug}', [AdminController::class, 'show'])->name('show');
            Route::post('{slug}', [AdminController::class, 'update'])->name('update');
            Route::post('{slug}/test', [AdminController::class, 'testProvider'])->name('test');
            Route::post('{slug}/identities', [AdminController::class, 'bind'])->name('bind');
            Route::post('{slug}/identities/{identityId}', [AdminController::class, 'updateIdentity'])->whereNumber('identityId')->name('identity');
            Route::post('{slug}/sessions/{sessionId}/revoke', [AdminController::class, 'revokeSession'])->whereUuid('sessionId')->name('revoke');
        });
});
