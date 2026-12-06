<?php

use App\Http\Controllers\Web\GroupPolicy\GpoActivityController;
use App\Http\Controllers\Web\GroupPolicy\GpoCatalogController;
use App\Http\Controllers\Web\GroupPolicy\GpoController;
use App\Http\Controllers\Web\GroupPolicy\GpoFilterController;
use App\Http\Controllers\Web\GroupPolicy\GpoLinkController;
use App\Http\Controllers\Web\GroupPolicy\GpoSetupController;
use Illuminate\Support\Facades\Route;

/*
 | Group Policy (Samba AD). The whole module exists only while an enabled Samba AD connection exists (module.gpo answers 404
 | otherwise). gpo.view: GPOs, containers, history and PC reports. gpo.manage: every change and asking PCs to refresh or report.
 | GPO identifiers appear in URLs without braces.
 */
Route::middleware(['auth', 'module.gpo'])->prefix('admin/group-policy')->name('admin.gpo.')->group(function () {
    $guid = '[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}';

    Route::middleware('permission:gpo.view')->group(function () use ($guid) {
        Route::get('/', [GpoController::class, 'index'])->name('index');
        Route::get('/containers', [GpoLinkController::class, 'containers'])->name('containers');
        Route::get('/history', [GpoActivityController::class, 'history'])->name('history');
        Route::get('/settings-list', [GpoCatalogController::class, 'index'])->name('catalog');
        Route::get('/wmi-filters', [GpoFilterController::class, 'wmiIndex'])->name('wmi');
        Route::get('/gpos/{guid}', [GpoController::class, 'show'])->where('guid', $guid)->name('show');
        Route::get('/devices/{deviceId}', [GpoActivityController::class, 'device'])->whereUuid('deviceId')->name('device');
    });

    Route::middleware(['permission:gpo.manage', 'throttle:20,1'])->group(function () use ($guid) {
        Route::post('/gpos', [GpoController::class, 'store'])->name('store');
        Route::post('/gpos/{guid}/delete', [GpoController::class, 'destroy'])->where('guid', $guid)->name('destroy');
        Route::post('/gpos/{guid}/rename', [GpoController::class, 'rename'])->where('guid', $guid)->name('rename');
        Route::post('/gpos/{guid}/copy', [GpoController::class, 'copy'])->where('guid', $guid)->name('copy');
        Route::post('/gpos/{guid}/security-filter', [GpoFilterController::class, 'securityFilter'])->where('guid', $guid)->name('security-filter');
        Route::post('/gpos/{guid}/wmi-filter', [GpoFilterController::class, 'wmiLink'])->where('guid', $guid)->name('wmi-link');
        Route::get('/gpos/{guid}/export', [GpoFilterController::class, 'export'])->where('guid', $guid)->name('export');
        Route::post('/import', [GpoFilterController::class, 'import'])->name('import');
        Route::post('/wmi-filters', [GpoFilterController::class, 'wmiStore'])->name('wmi.store');
        Route::post('/wmi-filters/{id}/delete', [GpoFilterController::class, 'wmiDestroy'])->where('id', $guid)->name('wmi.destroy');
        Route::post('/settings-list/admx', [GpoFilterController::class, 'admxImport'])->name('catalog.admx');
        Route::post('/settings-list/admx/delete', [GpoFilterController::class, 'admxRemove'])->name('catalog.admx.destroy');
        Route::post('/gpos/{guid}/status', [GpoController::class, 'status'])->where('guid', $guid)->name('status');
        Route::post('/gpos/{guid}/settings', [GpoController::class, 'settings'])->where('guid', $guid)->name('settings');
        Route::post('/gpos/{guid}/settings/read', [GpoController::class, 'readSettings'])->where('guid', $guid)->name('settings.read');
        Route::post('/capability', [GpoController::class, 'checkCapability'])->name('capability');
        Route::post('/settings-list', [GpoCatalogController::class, 'store'])->name('catalog.store');
        Route::post('/settings-list/{id}', [GpoCatalogController::class, 'update'])->whereUuid('id')->name('catalog.update');
        Route::post('/settings-list/{id}/delete', [GpoCatalogController::class, 'destroy'])->whereUuid('id')->name('catalog.destroy');
        Route::post('/links', [GpoLinkController::class, 'link'])->name('links.store');
        Route::post('/links/update', [GpoLinkController::class, 'update'])->name('links.update');
        Route::post('/links/delete', [GpoLinkController::class, 'unlink'])->name('links.destroy');
        Route::post('/links/move', [GpoLinkController::class, 'move'])->name('links.move');
        Route::post('/containers/inheritance', [GpoLinkController::class, 'inheritance'])->name('containers.inheritance');
        Route::post('/containers/ou', [GpoLinkController::class, 'createOu'])->name('containers.ou.store');
        Route::post('/containers/ou/delete', [GpoLinkController::class, 'deleteOu'])->name('containers.ou.destroy');
        Route::post('/containers/ou/rename', [GpoLinkController::class, 'renameOu'])->name('containers.ou.rename');
        Route::post('/containers/ou/move', [GpoLinkController::class, 'moveOu'])->name('containers.ou.move');
        Route::post('/containers/gpos', [GpoLinkController::class, 'createGpo'])->name('containers.gpos.store');
        Route::post('/containers/computers/move', [GpoLinkController::class, 'moveComputer'])->name('containers.computers.move');
        Route::post('/devices/{deviceId}/refresh', [GpoActivityController::class, 'refresh'])->whereUuid('deviceId')->name('devices.refresh');
        Route::post('/devices/{deviceId}/report', [GpoActivityController::class, 'report'])->whereUuid('deviceId')->name('devices.report');
    });

    Route::middleware(['permission:gpo.manage', 'throttle:5,1'])->group(function () {
        Route::post('/containers/jobs', [GpoActivityController::class, 'containerJobs'])->name('containers.jobs');
        Route::post('/containers/ou/many', [GpoLinkController::class, 'createOus'])->name('containers.ou.many');
        Route::post('/connection/host-key', [GpoSetupController::class, 'hostKey'])->name('setup.host-key');
        Route::post('/connection/host-key/trust', [GpoSetupController::class, 'trustHostKey'])->name('setup.trust');
        Route::post('/connection/setup', [GpoSetupController::class, 'run'])->name('setup.run');
        Route::post('/connection/forget-admin-password', [GpoSetupController::class, 'forgetStored'])->name('setup.forget');
        Route::post('/unlock', [GpoSetupController::class, 'unlock'])->name('unlock');
        Route::post('/lock', [GpoSetupController::class, 'lock'])->name('lock');
    });

    Route::get('/connection', [GpoSetupController::class, 'show'])->middleware('permission:gpo.manage')->name('setup');
});
