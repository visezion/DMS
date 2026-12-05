<?php

use App\Http\Controllers\Web\Directory\AccessController;
use App\Http\Controllers\Web\Directory\ComputersController;
use App\Http\Controllers\Web\Directory\GroupsController;
use App\Http\Controllers\Web\Directory\LapsController;
use App\Http\Controllers\Web\Directory\OverviewController;
use App\Http\Controllers\Web\Directory\SecurityKeysController;
use App\Http\Controllers\Web\Directory\SourcesController;
use App\Http\Controllers\Web\Directory\SsoController;
use App\Http\Controllers\Web\Directory\UsersController;
use App\Http\Controllers\Web\Directory\WebauthnLoginController;
use Illuminate\Support\Facades\Route;

/*
 | Identity & access (docs/strategy/IDENTITY.md). Required from routes/web.php.
 | directory.view: read pages. directory.manage: change directory objects, run syncs. directory.laps.reveal: show a local-admin
 | password (re-authentication, audit, optional approval). directory.access.manage / .approve: temporary admin rights.
 | Sign-in routes (SSO, security-key sign-in) are guest routes: they only act on the session of a person who already passed the
 | password step or is mid-SSO.
 */
Route::middleware('throttle:admin-login')->group(function () {
    Route::get('/admin/sso/callback', [SsoController::class, 'callback'])->name('admin.sso.callback');
    Route::get('/admin/sso/{instance}/start', [SsoController::class, 'start'])->where('instance', '[A-Za-z0-9-]+')->name('admin.sso.redirect');
    Route::post('/admin/login/mfa/webauthn/options', [WebauthnLoginController::class, 'options'])->name('admin.login.webauthn.options');
    Route::post('/admin/login/mfa/webauthn', [WebauthnLoginController::class, 'verify'])->name('admin.login.webauthn.verify');
});

Route::middleware('auth')->group(function () {
    Route::get('/admin/account/security-keys', [SecurityKeysController::class, 'index'])->name('admin.account.keys');
    Route::post('/admin/account/security-keys/options', [SecurityKeysController::class, 'options'])->middleware('throttle:20,1')->name('admin.account.keys.options');
    Route::post('/admin/account/security-keys', [SecurityKeysController::class, 'register'])->middleware('throttle:20,1')->name('admin.account.keys.register');
    Route::post('/admin/account/security-keys/{id}/delete', [SecurityKeysController::class, 'destroy'])->middleware('throttle:10,1')->name('admin.account.keys.delete');
    Route::post('/admin/account/recovery-codes', [SecurityKeysController::class, 'recoveryCodes'])->middleware('throttle:5,1')->name('admin.account.recovery');

    Route::prefix('admin/directory')->name('admin.directory.')->group(function () {
        Route::middleware('permission:directory.view')->group(function () {
            Route::get('/', [OverviewController::class, 'index'])->name('index');
            Route::get('/users', [UsersController::class, 'index'])->name('users.index');
            Route::get('/users/export', [UsersController::class, 'export'])->name('users.export');
            Route::get('/users/{id}', [UsersController::class, 'show'])->where('id', '[0-9a-f-]{36}')->name('users.show');
            Route::get('/groups', [GroupsController::class, 'index'])->name('groups.index');
            Route::get('/groups/{id}', [GroupsController::class, 'show'])->where('id', '[0-9a-f-]{36}')->name('groups.show');
            Route::get('/computers', [ComputersController::class, 'index'])->name('computers.index');
            Route::get('/sources', [SourcesController::class, 'index'])->name('sources.index');
            Route::get('/laps', [LapsController::class, 'index'])->name('laps.index');
            Route::get('/laps/{id}', [LapsController::class, 'show'])->where('id', '[0-9a-f-]{36}')->name('laps.show');
            Route::get('/access', [AccessController::class, 'index'])->name('access.index');
        });

        Route::middleware('permission:directory.manage')->group(function () {
            Route::get('/users/import', [UsersController::class, 'importForm'])->name('users.import');
            Route::post('/users/import', [UsersController::class, 'import'])->name('users.import.run');
            Route::post('/users', [UsersController::class, 'store'])->name('users.store');
            Route::post('/users/{id}', [UsersController::class, 'update'])->where('id', '[0-9a-f-]{36}')->name('users.update');
            Route::post('/users/{id}/state', [UsersController::class, 'state'])->where('id', '[0-9a-f-]{36}')->name('users.state');
            Route::post('/ous', [UsersController::class, 'storeOu'])->name('ous.store');
            Route::post('/ous/{id}/delete', [UsersController::class, 'deleteOu'])->where('id', '[0-9a-f-]{36}')->name('ous.delete');
            Route::post('/groups', [GroupsController::class, 'store'])->name('groups.store');
            Route::post('/groups/{id}', [GroupsController::class, 'update'])->where('id', '[0-9a-f-]{36}')->name('groups.update');
            Route::post('/groups/{id}/delete', [GroupsController::class, 'destroy'])->where('id', '[0-9a-f-]{36}')->name('groups.delete');
            Route::post('/groups/{id}/members', [GroupsController::class, 'addMember'])->where('id', '[0-9a-f-]{36}')->name('groups.members.add');
            Route::post('/groups/{id}/members/remove', [GroupsController::class, 'removeMember'])->where('id', '[0-9a-f-]{36}')->name('groups.members.remove');
            Route::post('/computers', [ComputersController::class, 'store'])->name('computers.store');
            Route::post('/computers/auto-link', [ComputersController::class, 'autoLink'])->name('computers.auto-link');
            Route::post('/computers/{id}/link', [ComputersController::class, 'link'])->where('id', '[0-9a-f-]{36}')->name('computers.link');
            Route::post('/sources/{instance}/sync', [SourcesController::class, 'sync'])->middleware('throttle:10,1')->where('instance', '[A-Za-z0-9-]+')->name('sources.sync');
            Route::post('/sources/policy', [SourcesController::class, 'policy'])->name('sources.policy');
            Route::post('/laps', [LapsController::class, 'enroll'])->name('laps.enroll');
            Route::post('/laps/{id}/rotate', [LapsController::class, 'rotate'])->where('id', '[0-9a-f-]{36}')->name('laps.rotate');
        });

        Route::post('/laps/{id}/request-reveal', [LapsController::class, 'requestReveal'])->where('id', '[0-9a-f-]{36}')->middleware('permission:directory.laps.reveal')->name('laps.request-reveal');
        Route::post('/laps/{id}/reveal', [LapsController::class, 'reveal'])->where('id', '[0-9a-f-]{36}')->middleware(['permission:directory.laps.reveal', 'throttle:10,1'])->name('laps.reveal');
        Route::post('/laps/approvals/{approvalId}', [LapsController::class, 'decide'])->where('approvalId', '[0-9a-f-]{36}')->middleware('permission:directory.access.approve')->name('laps.decide');

        Route::post('/access', [AccessController::class, 'request'])->middleware('permission:directory.access.manage')->name('access.request');
        Route::post('/access/{id}/revoke', [AccessController::class, 'revoke'])->where('id', '[0-9a-f-]{36}')->middleware('permission:directory.access.manage')->name('access.revoke');
        Route::post('/access/{id}/decide', [AccessController::class, 'decide'])->where('id', '[0-9a-f-]{36}')->middleware('permission:directory.access.approve')->name('access.decide');
    });
});
