<?php

use App\Http\Controllers\Web\Printing\PrinterController;
use App\Http\Controllers\Web\Printing\PrintingPapercutClientController;
use App\Http\Controllers\Web\Printing\PrintingPapercutController;
use App\Http\Controllers\Web\Printing\PrintProfileController;
use App\Http\Controllers\Web\Printing\PrintQueueController;
use App\Http\Controllers\Web\Printing\PrintServerSetupController;
use App\Http\Controllers\Web\Printing\PrintingController;
use App\Http\Controllers\Web\Printing\WindowsShareController;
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
    Route::get('/papercut-client', [PrintingPapercutClientController::class, 'show'])->middleware('permission:printing.view')->name('papercut-client');
    // The PCs behind one number of "PCs by printer sync status" on the overview.
    Route::get('/pcs', [\App\Http\Controllers\Web\Printing\PrintingPcsController::class, 'index'])->middleware('permission:printing.view')->name('pcs');
    Route::get('/profiles', [PrintProfileController::class, 'index'])->middleware('permission:printing.view')->name('profiles.index');
    Route::get('/profiles/new', [PrintProfileController::class, 'create'])->middleware('permission:printing.manage')->name('profiles.create');
    Route::get('/profiles/{profileId}', [PrintProfileController::class, 'show'])->middleware('permission:printing.view')->whereUuid('profileId')->name('profiles.show');
    // Uploading the client makes a package and installing it assigns a package to groups: both also need packages.write.
    Route::post('/papercut-client/upload', [PrintingPapercutClientController::class, 'upload'])->middleware(['permission:printing.manage', 'permission:packages.write', 'throttle:10,1'])->name('papercut-client.upload');
    Route::post('/papercut-client/server', [PrintingPapercutClientController::class, 'saveServer'])->middleware(['permission:printing.manage', 'throttle:30,1'])->name('papercut-client.server');
    Route::post('/papercut-client/deploy', [PrintingPapercutClientController::class, 'deploy'])->middleware(['permission:printing.deploy', 'permission:packages.write', 'throttle:20,1'])->name('papercut-client.deploy');

    // Printing UX (easy setup): give ticked printers to a group. Registered before /printers/{printerId} so that path is not taken for an id.
    Route::post('/printers/assign-bulk', [PrinterController::class, 'assignBulk'])->middleware(['permission:printing.deploy', 'throttle:30,1'])->name('printers.assign-bulk');

    Route::middleware('permission:printing.manage')->group(function () {
        Route::get('/printers/new', [PrinterController::class, 'create'])->name('printers.create');
        // Printing UX (easy setup): add by address, read queue names for the form.
        Route::post('/printers/by-address', [PrinterController::class, 'addByAddress'])->middleware('throttle:30,1')->name('printers.by-address');
        Route::post('/printers/queue-names', [PrintQueueController::class, 'names'])->middleware('throttle:20,1')->name('printers.queue-names');
        Route::post('/printers', [PrinterController::class, 'store'])->middleware('throttle:30,1')->name('printers.store');
        Route::get('/printers/{printerId}/edit', [PrinterController::class, 'edit'])->name('printers.edit');
        Route::post('/printers/{printerId}', [PrinterController::class, 'update'])->middleware('throttle:30,1')->name('printers.update');
        Route::post('/printers/{printerId}/delete', [PrinterController::class, 'destroy'])->middleware('throttle:30,1')->name('printers.delete');
        Route::post('/settings', [PrintingController::class, 'updateSettings'])->middleware('throttle:30,1')->name('settings.update');
        Route::post('/profiles', [PrintProfileController::class, 'store'])->middleware('throttle:30,1')->name('profiles.store');
        Route::post('/profiles/import/preview', [PrintProfileController::class, 'importPreview'])->middleware('throttle:20,1')->name('profiles.import.preview');
        Route::post('/profiles/import', [PrintProfileController::class, 'import'])->middleware('throttle:20,1')->name('profiles.import');
        Route::post('/profiles/printers/quick-add', [PrintProfileController::class, 'quickAddPrinter'])->middleware('throttle:30,1')->name('profiles.quick-add');
        Route::post('/profiles/tickets/upload', [PrintProfileController::class, 'uploadTicket'])->middleware('throttle:20,1')->name('profiles.tickets.upload');
        Route::post('/profiles/tickets/{ticketId}/delete', [PrintProfileController::class, 'deleteTicket'])->middleware('throttle:30,1')->whereUuid('ticketId')->name('profiles.tickets.delete');
        Route::post('/profiles/capture', [PrintProfileController::class, 'capture'])->middleware('throttle:20,1')->name('profiles.capture');
        Route::post('/profiles/{profileId}', [PrintProfileController::class, 'update'])->middleware('throttle:30,1')->whereUuid('profileId')->name('profiles.update');
        Route::post('/profiles/{profileId}/delete', [PrintProfileController::class, 'destroy'])->middleware('throttle:30,1')->whereUuid('profileId')->name('profiles.delete');
        Route::post('/profiles/{profileId}/duplicate', [PrintProfileController::class, 'duplicate'])->middleware('throttle:30,1')->whereUuid('profileId')->name('profiles.duplicate');
        Route::get('/profiles/{profileId}/export', [PrintProfileController::class, 'export'])->middleware('throttle:30,1')->whereUuid('profileId')->name('profiles.export');
        Route::post('/servers/{serverId}/queues/import', [PrintQueueController::class, 'import'])->middleware('throttle:20,1')->name('servers.queues.import');
        Route::post('/servers/{serverId}/queues/add-printers', [PrintQueueController::class, 'addPrinters'])->middleware('throttle:20,1')->name('servers.queues.add');
        Route::post('/servers/{serverId}/queues/create', [PrintQueueController::class, 'create'])->middleware('throttle:10,1')->name('servers.queues.create');
        Route::post('/servers/{serverId}/queues/remove', [PrintQueueController::class, 'remove'])->middleware('throttle:10,1')->name('servers.queues.remove');
        // Shared printers of a Windows or Samba print server (read only, from the DMS server), added as printers by ticking them.
        Route::get('/servers/{serverId}/windows-shares', [WindowsShareController::class, 'index'])->middleware('throttle:20,1')->name('windows-shares');
        Route::post('/servers/{serverId}/windows-shares', [WindowsShareController::class, 'add'])->middleware('throttle:20,1')->name('windows-shares.add');
        Route::post('/servers/no-server',[PrintServerSetupController::class, 'noServer'])->middleware('throttle:30,1')->name('servers.no-server');
        Route::post('/papercut/refresh', [PrintingPapercutController::class, 'refresh'])->middleware('throttle:12,1')->name('papercut.refresh');
        Route::post('/papercut/check-user', [PrintingPapercutController::class, 'checkUser'])->middleware('throttle:30,1')->name('papercut.check-user');
        // Preparing a print server changes the connector's secrets: it also needs the integrations permission.
        Route::middleware('permission:settings.manage')->group(function () {
            Route::post('/servers/{serverId}/setup/key', [PrintServerSetupController::class, 'generateKey'])->middleware('throttle:10,1')->name('servers.setup.key');
            Route::post('/servers/{serverId}/setup/script', [PrintServerSetupController::class, 'script'])->middleware('throttle:30,1')->name('servers.setup.script');
            Route::post('/servers/{serverId}/setup/fingerprint', [PrintServerSetupController::class, 'fingerprint'])->middleware('throttle:20,1')->name('servers.setup.fingerprint');
        });
    });

    Route::middleware('permission:printing.deploy')->group(function () {
        Route::post('/printers/{printerId}/assignments', [PrinterController::class, 'assign'])->middleware('throttle:60,1')->name('printers.assign');
        Route::post('/printers/{printerId}/assignments/{assignmentId}/delete', [PrinterController::class, 'unassign'])->middleware('throttle:60,1')->name('printers.unassign');
        Route::post('/devices/{deviceId}/sync', [PrintingController::class, 'syncDevice'])->middleware('throttle:30,1')->name('devices.sync');
        Route::post('/profiles/assignments', [PrintProfileController::class, 'assignPicked'])->middleware('throttle:60,1')->name('profiles.assign-picked');
        Route::post('/profiles/{profileId}/assignments', [PrintProfileController::class, 'assign'])->middleware('throttle:60,1')->whereUuid('profileId')->name('profiles.assign');
        Route::post('/profiles/{profileId}/assignments/{assignmentId}/delete', [PrintProfileController::class, 'unassign'])->middleware('throttle:60,1')->whereUuid(['profileId', 'assignmentId'])->name('profiles.unassign');
    });
});
