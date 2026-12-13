<?php

use App\Http\Controllers\Api\V1\RelayController;
use App\Http\Controllers\Web\Relay\RelayAdminController;
use App\Http\Middleware\ForceJsonRequest;
use App\Http\Middleware\VerifyRelayRequest;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

/*
 | Branch relays (docs/strategy/AGENT_GATEWAY.md section 7). Required from routes/web.php.
 |
 | Relay-facing API (machine to machine, no session, no CSRF): POST /api/v1/relay/enroll (one-time token) and
 | POST /api/v1/relay/heartbeat (Ed25519-signed by the relay, replay-protected).
 | Admin console: /admin/relays. relays.view lists and shows status; relays.manage registers relays, creates one-time tokens,
 | disables, enables and revokes. Every change is audited.
 */
Route::prefix('api/v1/relay')->withoutMiddleware([ValidateCsrfToken::class])->middleware(ForceJsonRequest::class)->group(function () {
    Route::post('/enroll', [RelayController::class, 'enroll'])->middleware('throttle:30,1');
    Route::post('/heartbeat', [RelayController::class, 'heartbeat'])->middleware(['throttle:240,1', VerifyRelayRequest::class]);
});

Route::middleware('auth')->prefix('admin/relays')->name('admin.relays.')->group(function () {
    Route::get('/', [RelayAdminController::class, 'index'])->name('index');
    Route::post('/', [RelayAdminController::class, 'store'])->name('store');
    Route::post('/{relayId}', [RelayAdminController::class, 'update'])->name('update');
    Route::post('/{relayId}/token', [RelayAdminController::class, 'token'])->name('token');
    Route::post('/{relayId}/token/revoke', [RelayAdminController::class, 'revokeToken'])->name('token.revoke');
    Route::post('/{relayId}/disable', [RelayAdminController::class, 'disable'])->name('disable');
    Route::post('/{relayId}/enable', [RelayAdminController::class, 'enable'])->name('enable');
    Route::post('/{relayId}/revoke', [RelayAdminController::class, 'revoke'])->name('revoke');
    Route::post('/{relayId}/remove', [RelayAdminController::class, 'destroy'])->name('remove');
});
