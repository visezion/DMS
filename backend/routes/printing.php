<?php

use App\Http\Controllers\Web\Printing\PrinterController;
use App\Http\Controllers\Web\Printing\PrintingController;
use Illuminate\Support\Facades\Route;

/*
 | Printing (docs/strategy/PRINTING.md). Required from routes/web.php.
 | printing.view: look. printing.manage: printers, print servers, settings. printing.deploy: who gets which printer, sync now.
 | Nothing here prints or changes a PC directly: edits mark PCs dirty and the sync engine sends the print_sync job.
 */
Route::middleware('auth')->prefix('admin/printing')->name('admin.printing.')->group(function () {
    Route::get('/', [PrintingController::class, 'index'])->middleware('permission:printing.view')->name('index');
    Route::get('/servers', [PrintingController::class, 'servers'])->middleware('permission:printing.view')->name('servers');
    Route::get('/settings', [PrintingController::class, 'settings'])->middleware('permission:printing.view')->name('settings');
    Route::get('/printers', [PrinterController::class, 'index'])->middleware('permission:printing.view')->name('printers.index');

    Route::middleware('permission:printing.manage')->group(function () {
        Route::get('/printers/new', [PrinterController::class, 'create'])->name('printers.create');
        Route::post('/printers', [PrinterController::class, 'store'])->middleware('throttle:30,1')->name('printers.store');
        Route::get('/printers/{printerId}/edit', [PrinterController::class, 'edit'])->name('printers.edit');
        Route::post('/printers/{printerId}', [PrinterController::class, 'update'])->middleware('throttle:30,1')->name('printers.update');
        Route::post('/printers/{printerId}/delete', [PrinterController::class, 'destroy'])->middleware('throttle:30,1')->name('printers.delete');
        Route::post('/settings', [PrintingController::class, 'updateSettings'])->middleware('throttle:30,1')->name('settings.update');
    });

    Route::middleware('permission:printing.deploy')->group(function () {
        Route::post('/printers/{printerId}/assignments', [PrinterController::class, 'assign'])->middleware('throttle:60,1')->name('printers.assign');
        Route::post('/printers/{printerId}/assignments/{assignmentId}/delete', [PrinterController::class, 'unassign'])->middleware('throttle:60,1')->name('printers.unassign');
        Route::post('/devices/{deviceId}/sync', [PrintingController::class, 'syncDevice'])->middleware('throttle:30,1')->name('devices.sync');
    });
});
