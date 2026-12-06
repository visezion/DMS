<?php

use App\Http\Controllers\Web\Imaging\BootEnvironmentController;
use App\Http\Controllers\Web\Imaging\DriverPackController;
use App\Http\Controllers\Web\Imaging\ImageLibraryController;
use App\Http\Controllers\Web\Imaging\ImagingDeploymentController;
use App\Http\Controllers\Web\Imaging\ImagingFleetController;
use App\Http\Controllers\Web\Imaging\ImagingUploadController;
use App\Http\Controllers\Web\Imaging\SealedAgentController;
use Illuminate\Support\Facades\Route;

/*
| Imaging (golden images): the image library, WinPE boot environments and driver packs. Uploads are resumable (chunks of at most
| imaging.chunk_bytes, so a 100 MB proxy limit is never hit) and hashed by the server before anything may use them.
*/
Route::middleware(['auth'])->prefix('admin/imaging')->name('admin.imaging.')->group(function () {
    Route::middleware('permission:imaging.view')->group(function () {
        Route::get('/', [ImageLibraryController::class, 'index'])->name('index');
        Route::get('/images/{image}', [ImageLibraryController::class, 'show'])->whereUuid('image')->name('show');
        Route::get('/boot', [BootEnvironmentController::class, 'index'])->name('boot');
        Route::get('/drivers', [DriverPackController::class, 'index'])->name('drivers');
    });

    Route::middleware(['permission:imaging.manage', 'throttle:30,1'])->group(function () {
        Route::post('/images', [ImageLibraryController::class, 'store'])->name('store');
        Route::post('/images/{image}', [ImageLibraryController::class, 'update'])->whereUuid('image')->name('update');
        Route::post('/images/{image}/delete', [ImageLibraryController::class, 'destroy'])->whereUuid('image')->name('destroy');
        Route::post('/images/{image}/versions', [ImageLibraryController::class, 'storeVersion'])->whereUuid('image')->name('versions.store');
        Route::post('/versions/{version}', [ImageLibraryController::class, 'updateVersion'])->whereUuid('version')->name('versions.update');
        Route::post('/versions/{version}/attest', [ImageLibraryController::class, 'attest'])->whereUuid('version')->name('versions.attest');
        Route::post('/versions/{version}/approve', [ImageLibraryController::class, 'approve'])->whereUuid('version')->name('versions.approve');
        Route::post('/versions/{version}/retire', [ImageLibraryController::class, 'retire'])->whereUuid('version')->name('versions.retire');
        Route::post('/versions/{version}/delete', [ImageLibraryController::class, 'destroyVersion'])->whereUuid('version')->name('versions.destroy');

        Route::post('/boot', [BootEnvironmentController::class, 'store'])->name('boot.store');
        Route::post('/boot/{environment}/activate', [BootEnvironmentController::class, 'activate'])->whereUuid('environment')->name('boot.activate');
        Route::post('/boot/{environment}/retire', [BootEnvironmentController::class, 'retire'])->whereUuid('environment')->name('boot.retire');
        Route::post('/boot/{environment}/delete', [BootEnvironmentController::class, 'destroy'])->whereUuid('environment')->name('boot.destroy');

        Route::post('/drivers', [DriverPackController::class, 'store'])->name('drivers.store');
        Route::post('/drivers/{pack}/toggle', [DriverPackController::class, 'toggle'])->whereUuid('pack')->name('drivers.toggle');
        Route::post('/drivers/{pack}/delete', [DriverPackController::class, 'destroy'])->whereUuid('pack')->name('drivers.destroy');

        Route::post('/files/register', [ImagingUploadController::class, 'register'])->name('files.register');
        Route::post('/uploads/{file}/delete', [ImagingUploadController::class, 'abort'])->whereUuid('file')->name('uploads.destroy');
    });

    // The uploader: many requests per file (one per chunk), so its own generous limit.
    Route::middleware(['permission:imaging.manage', 'throttle:600,1'])->group(function () {
        Route::post('/uploads', [ImagingUploadController::class, 'start'])->name('uploads.start');
        Route::get('/uploads/{file}', [ImagingUploadController::class, 'show'])->whereUuid('file')->name('uploads.show');
        Route::put('/uploads/{file}', [ImagingUploadController::class, 'append'])->whereUuid('file')->name('uploads.append');
        Route::delete('/uploads/{file}', [ImagingUploadController::class, 'abort'])->whereUuid('file')->name('uploads.abort');
    });

    // Deployments (re-image), capture, group images, USB kits, readiness.
    Route::middleware('permission:imaging.view')->group(function () {
        Route::get('/deployments', [ImagingDeploymentController::class, 'index'])->name('deployments');
        Route::get('/deployments/{deployment}', [ImagingDeploymentController::class, 'show'])->whereUuid('deployment')->name('deployments.show');
        Route::get('/group-images', [ImagingFleetController::class, 'assignments'])->name('assignments');
        Route::get('/kits', [ImagingFleetController::class, 'kits'])->name('kits');
        Route::get('/readiness', [ImagingFleetController::class, 'readiness'])->name('readiness');
        Route::get('/sealed-agent', [SealedAgentController::class, 'index'])->name('sealed');
    });
    Route::middleware(['permission:imaging.deploy', 'throttle:30,1'])->group(function () {
        Route::get('/versions/{version}/deploy', [ImagingDeploymentController::class, 'create'])->whereUuid('version')->name('deploy');
        Route::post('/versions/{version}/deploy/review', [ImagingDeploymentController::class, 'review'])->whereUuid('version')->name('deploy.review');
        Route::post('/versions/{version}/deploy', [ImagingDeploymentController::class, 'store'])->whereUuid('version')->name('deploy.store');
        Route::post('/deployments/{deployment}/cancel', [ImagingDeploymentController::class, 'cancel'])->whereUuid('deployment')->name('deployments.cancel');
        Route::post('/group-images', [ImagingFleetController::class, 'assign'])->name('assignments.store');
        Route::post('/group-images/{assignment}/delete', [ImagingFleetController::class, 'unassign'])->whereUuid('assignment')->name('assignments.destroy');
        Route::post('/kits', [ImagingFleetController::class, 'storeKit'])->name('kits.store');
        Route::post('/kits/{kit}/configuration', [ImagingFleetController::class, 'configuration'])->whereUuid('kit')->name('kits.configuration');
        Route::post('/kits/{kit}/revoke', [ImagingFleetController::class, 'revokeKit'])->whereUuid('kit')->name('kits.revoke');
        Route::get('/kit-tool', [ImagingFleetController::class, 'kitTool'])->name('kits.tool');
        // Sealed agent: profiles with the image enrolment token, and sealing an enrolled reference PC.
        Route::post('/sealed-agent', [SealedAgentController::class, 'store'])->name('sealed.store');
        Route::post('/sealed-agent/{profile}/token', [SealedAgentController::class, 'token'])->whereUuid('profile')->name('sealed.token');
        Route::post('/sealed-agent/{profile}/revoke', [SealedAgentController::class, 'revoke'])->whereUuid('profile')->name('sealed.revoke');
        Route::post('/sealed-agent/{profile}/seal', [SealedAgentController::class, 'seal'])->whereUuid('profile')->name('sealed.seal');
    });
    Route::post('/images/{image}/capture', [ImagingDeploymentController::class, 'capture'])->middleware(['permission:imaging.capture', 'throttle:10,1'])->whereUuid('image')->name('capture');

    // Downloading a library file (for example to build a USB kit on an admin PC).
    Route::get('/files/{file}/download', [ImagingUploadController::class, 'download'])->middleware(['permission:imaging.manage', 'throttle:30,1'])->whereUuid('file')->name('files.download');
});
