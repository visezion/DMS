<?php

use App\Http\Controllers\Web\Assets\AssetController;
use App\Http\Controllers\Web\Assets\SoftwareLicenseController;
use Illuminate\Support\Facades\Route;

/*
 | Assets & lifecycle (docs/strategy/ASSETS_AND_HELPDESK.md). Required from routes/web.php. The older read-only inventory pages
 | (/admin/assets, /hardware, /software, /clients) stay where they are; these routes add the register behind them.
 | assets.view: read pages, labels and CSV export. assets.manage: create, edit, assign, retire, import, licences, thresholds.
 */
Route::middleware('auth')->prefix('admin/assets')->name('admin.assets.')->group(function () {
    $id = '[0-9a-fA-F-]{36}';

    Route::get('/register', [AssetController::class, 'index'])->middleware('permission:assets.view')->name('register');
    Route::get('/register/new', [AssetController::class, 'create'])->middleware('permission:assets.manage')->name('register.create');
    Route::post('/register', [AssetController::class, 'store'])->middleware('permission:assets.manage')->name('register.store');
    Route::get('/register/export', [AssetController::class, 'export'])->middleware('permission:assets.view')->name('register.export');
    Route::get('/register/import', [AssetController::class, 'importForm'])->middleware('permission:assets.manage')->name('register.import');
    Route::post('/register/import', [AssetController::class, 'importPreview'])->middleware('permission:assets.manage')->name('register.import.preview');
    Route::post('/register/import/apply', [AssetController::class, 'importApply'])->middleware('permission:assets.manage')->name('register.import.apply');
    Route::post('/register/sync-inventory', [AssetController::class, 'syncInventory'])->middleware('permission:assets.manage')->name('register.sync');
    Route::get('/register/labels', [AssetController::class, 'labels'])->middleware('permission:assets.view')->name('register.labels');
    Route::get('/register/{assetId}', [AssetController::class, 'show'])->where('assetId', $id)->middleware('permission:assets.view')->name('register.show');
    Route::get('/register/{assetId}/edit', [AssetController::class, 'edit'])->where('assetId', $id)->middleware('permission:assets.manage')->name('register.edit');
    Route::get('/register/{assetId}/label', [AssetController::class, 'label'])->where('assetId', $id)->middleware('permission:assets.view')->name('register.label');
    Route::post('/register/{assetId}', [AssetController::class, 'update'])->where('assetId', $id)->middleware('permission:assets.manage')->name('register.update');
    Route::post('/register/{assetId}/service', [AssetController::class, 'service'])->where('assetId', $id)->middleware('permission:assets.manage')->name('register.service');
    Route::post('/register/{assetId}/retire', [AssetController::class, 'retire'])->where('assetId', $id)->middleware('permission:assets.manage')->name('register.retire');

    Route::get('/licences', [SoftwareLicenseController::class, 'index'])->middleware('permission:assets.view')->name('licences');
    Route::post('/licences', [SoftwareLicenseController::class, 'store'])->middleware('permission:assets.manage')->name('licences.store');
    Route::post('/licences/{licenseId}', [SoftwareLicenseController::class, 'update'])->where('licenseId', $id)->middleware('permission:assets.manage')->name('licences.update');
    Route::post('/licences/{licenseId}/delete', [SoftwareLicenseController::class, 'destroy'])->where('licenseId', $id)->middleware('permission:assets.manage')->name('licences.delete');

    Route::get('/planning', [SoftwareLicenseController::class, 'planning'])->middleware('permission:assets.view')->name('planning');
    Route::post('/planning', [SoftwareLicenseController::class, 'savePlanning'])->middleware('permission:assets.manage')->name('planning.save');
    Route::get('/reports', [SoftwareLicenseController::class, 'reports'])->middleware('permission:assets.view')->name('reports');
});
