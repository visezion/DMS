<?php

use App\Http\Controllers\Web\Backup\BackupAdminController;
use App\Http\Controllers\Web\Backup\ConfigHistoryController;
use Illuminate\Support\Facades\Route;

/*
 | Backup and disaster recovery (docs/strategy/BACKUP_AND_DR.md). Required from routes/web.php.
 |
 | /admin/backups: DMS server self-backup. backup.view sees status, backup.manage changes settings, runs, verifies and runs restore drills;
 | download of an (encrypted) archive needs platform.admin and the password again. There is deliberately NO restore route: restoring the
 | live system is `dmsctl restore` on the host.
 | /admin/backups/endpoints: optional endpoint file backup (restic), endpoint_backup.manage.
 | /admin/config-history: configuration versions, diff and rollback, config.history.view / config.history.rollback.
 */
Route::middleware('auth')->group(function () {
    Route::prefix('admin/backups')->name('admin.backups.')->group(function () {
        Route::get('/', [BackupAdminController::class, 'index'])->name('index');
        Route::post('/settings', [BackupAdminController::class, 'updateSettings'])->name('settings');
        Route::post('/key', [BackupAdminController::class, 'updateKey'])->name('key');
        Route::post('/run', [BackupAdminController::class, 'run'])->name('run');
        Route::post('/{id}/verify', [BackupAdminController::class, 'verify'])->name('verify');
        Route::post('/{id}/drill', [BackupAdminController::class, 'drill'])->name('drill');
        Route::post('/{id}/download', [BackupAdminController::class, 'download'])->name('download');

        Route::get('/endpoints', [BackupAdminController::class, 'endpoints'])->name('endpoints');
        Route::post('/endpoints/policies', [BackupAdminController::class, 'storePolicy'])->name('endpoints.policies.store');
        Route::post('/endpoints/policies/{id}/delete', [BackupAdminController::class, 'deletePolicy'])->name('endpoints.policies.delete');
        Route::post('/endpoints/policies/{id}/action', [BackupAdminController::class, 'endpointAction'])->name('endpoints.policies.action');
    });

    Route::prefix('admin/config-history')->name('admin.config-history.')->group(function () {
        Route::get('/', [ConfigHistoryController::class, 'index'])->name('index');
        Route::post('/{id}/rollback', [ConfigHistoryController::class, 'rollback'])->name('rollback');
    });
});
