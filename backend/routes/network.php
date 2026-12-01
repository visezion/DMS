<?php

use App\Http\Controllers\Web\Network\NetworkController;
use Illuminate\Support\Facades\Route;

/*
 | Network visibility. Required from routes/web.php.
 | network.view: look. network.manage: edit subnets, switches, SNMP credentials, the vendor list, decide about unknown devices, NetBox sync.
 | network.probe: start discovery, sweeps and switch polls on agents. There is no API route that scans: only a signed-in person can.
 */
Route::middleware('auth')->prefix('admin/network')->name('admin.network.')->group(function () {
    Route::get('/', [NetworkController::class, 'index'])->middleware('permission:network.view')->name('index');
    Route::get('/subnets', [NetworkController::class, 'subnets'])->middleware('permission:network.view')->name('subnets');
    Route::get('/unknown', [NetworkController::class, 'unknown'])->middleware('permission:network.view')->name('unknown');
    Route::get('/switches', [NetworkController::class, 'switches'])->middleware('permission:network.view')->name('switches');
    Route::get('/switches/{switchId}', [NetworkController::class, 'showSwitch'])->middleware('permission:network.view')->name('switches.show');
    Route::get('/search', [NetworkController::class, 'search'])->middleware('permission:network.view')->name('search');
    Route::get('/settings', [NetworkController::class, 'settings'])->middleware('permission:network.view')->name('settings');

    Route::middleware('permission:network.manage')->group(function () {
        Route::post('/subnets', [NetworkController::class, 'storeSubnet'])->name('subnets.store');
        Route::post('/subnets/{subnetId}', [NetworkController::class, 'updateSubnet'])->name('subnets.update');
        Route::post('/subnets/{subnetId}/delete', [NetworkController::class, 'deleteSubnet'])->name('subnets.delete');
        Route::post('/addresses/{addressId}/ignore', [NetworkController::class, 'ignore'])->name('addresses.ignore');
        Route::post('/addresses/{addressId}/unignore', [NetworkController::class, 'unignore'])->name('addresses.unignore');
        Route::post('/addresses/{addressId}/asset', [NetworkController::class, 'createAsset'])->name('addresses.asset');
        Route::post('/switches', [NetworkController::class, 'storeSwitch'])->name('switches.store');
        Route::post('/switches/{switchId}', [NetworkController::class, 'updateSwitch'])->name('switches.update');
        Route::post('/switches/{switchId}/delete', [NetworkController::class, 'deleteSwitch'])->name('switches.delete');
        Route::post('/credentials', [NetworkController::class, 'storeCredential'])->name('credentials.store');
        Route::post('/credentials/{credentialId}/delete', [NetworkController::class, 'deleteCredential'])->name('credentials.delete');
        Route::post('/oui', [NetworkController::class, 'importOui'])->name('oui.import');
        Route::post('/netbox/sync', [NetworkController::class, 'netboxSync'])->middleware('throttle:6,1')->name('netbox.sync');
    });

    Route::middleware('permission:network.probe')->group(function () {
        Route::post('/subnets/{subnetId}/discover', [NetworkController::class, 'discoverSubnet'])->middleware('throttle:30,1')->name('subnets.discover');
        Route::post('/devices/{deviceId}/discover', [NetworkController::class, 'discoverDevice'])->middleware('throttle:30,1')->name('devices.discover');
        Route::post('/switches/{switchId}/poll', [NetworkController::class, 'pollSwitch'])->middleware('throttle:30,1')->name('switches.poll');
    });
});
