<?php

use App\Http\Controllers\Web\Remote\RemoteController;
use Illuminate\Support\Facades\Route;

/*
 | Remote support. Required from routes/web.php.
 | remote.view: history and links. remote.start: request, open and end an attended session, confirm links. remote.unattended: approve
 | requests and open sessions the group rule allows without asking the user. Group rules need settings.manage.
 | There is deliberately no API route: only a signed-in person can start, approve or open a session.
 */
Route::middleware('auth')->prefix('admin/remote')->name('admin.remote.')->group(function () {
    Route::middleware('permission:remote.view')->group(function () {
        Route::get('/', [RemoteController::class, 'index'])->name('sessions');
        Route::get('/sessions/{id}', [RemoteController::class, 'show'])->name('sessions.show');
        Route::get('/links', [RemoteController::class, 'links'])->name('links');
        Route::get('/rules', [RemoteController::class, 'rules'])->name('rules');
    });
    Route::middleware('permission:remote.start')->group(function () {
        Route::post('/devices/{deviceId}/sessions', [RemoteController::class, 'store'])->name('sessions.store');
        Route::post('/devices/{deviceId}/links', [RemoteController::class, 'saveLink'])->name('links.save');
        Route::post('/sessions/{id}/cancel', [RemoteController::class, 'cancel'])->name('sessions.cancel');
        Route::post('/sessions/{id}/connect', [RemoteController::class, 'connect'])->middleware('throttle:20,1')->name('sessions.connect');
        Route::post('/sessions/{id}/end', [RemoteController::class, 'end'])->name('sessions.end');
        Route::post('/links/match/{provider}', [RemoteController::class, 'match'])->where('provider', '[a-z]+')->middleware('throttle:10,1')->name('links.match');
        Route::post('/links/{id}/confirm', [RemoteController::class, 'confirmLink'])->name('links.confirm');
        Route::post('/links/{id}/remove', [RemoteController::class, 'removeLink'])->name('links.remove');
    });
    Route::middleware('permission:remote.unattended')->group(function () {
        Route::post('/sessions/{id}/approve', [RemoteController::class, 'approve'])->name('sessions.approve');
        Route::post('/sessions/{id}/decline', [RemoteController::class, 'decline'])->name('sessions.decline');
    });
    Route::middleware('permission:settings.manage')->group(function () {
        Route::post('/rules', [RemoteController::class, 'saveRule'])->name('rules.save');
        Route::post('/rules/{id}/delete', [RemoteController::class, 'deleteRule'])->name('rules.delete');
    });
});
