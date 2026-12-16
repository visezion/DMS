<?php

use App\Http\Controllers\Web\CertificatesController;
use App\Http\Controllers\Web\SetupWizardController;
use Illuminate\Support\Facades\Route;

/*
| First-run setup wizard, public root certificate and Settings > Certificates & trust.
| Required from routes/web.php. The wizard answers 404 unless setup is incomplete and needs the one-time token
| from `php artisan dms:setup --web` (docs/strategy/SETUP_AND_PKI.md).
*/
Route::prefix('setup')->name('setup.')->group(function () {
    Route::get('/', [SetupWizardController::class, 'entry'])->name('entry');
    Route::post('/unlock', [SetupWizardController::class, 'unlock'])->middleware('throttle:6,1')->name('unlock');
    Route::get('/{step}', [SetupWizardController::class, 'step'])->whereIn('step', ['organization', 'admin', 'urls', 'pki', 'summary'])->name('step');
    Route::post('/organization', [SetupWizardController::class, 'saveOrganization'])->name('organization.save');
    Route::post('/admin', [SetupWizardController::class, 'saveAdmin'])->name('admin.save');
    Route::post('/admin/mfa', [SetupWizardController::class, 'confirmMfa'])->middleware('throttle:10,1')->name('admin.mfa');
    Route::post('/admin/mfa-reset', [SetupWizardController::class, 'resetMfa'])->name('admin.mfa-reset');
    Route::post('/urls', [SetupWizardController::class, 'saveUrls'])->name('urls.save');
    Route::post('/pki', [SetupWizardController::class, 'savePki'])->name('pki.save');
    Route::post('/complete', [SetupWizardController::class, 'complete'])->name('complete');
});

// The root CA certificate is public information (it contains no secret); verify its fingerprint out of band.
Route::get('/pki/root-ca.pem', [SetupWizardController::class, 'rootCertificate'])->name('pki.root-ca');

Route::middleware(['auth', 'permission:platform.admin'])->prefix('admin/settings/certificates')->name('admin.settings.certificates.')->group(function () {
    Route::get('/', [CertificatesController::class, 'index'])->name('index');
    Route::get('/root-ca.pem', [CertificatesController::class, 'downloadRoot'])->name('root');
    Route::post('/renew', [CertificatesController::class, 'renew'])->middleware('throttle:10,1')->name('renew');
    Route::post('/rotate-issuing', [CertificatesController::class, 'rotateIssuing'])->middleware('throttle:5,1')->name('rotate');
    Route::post('/trust-root', [CertificatesController::class, 'createTrustRoot'])->middleware('throttle:5,1')->name('trust-root');
    Route::post('/code-signing/rotate', [CertificatesController::class, 'rotateCodeSigning'])->middleware('throttle:5,1')->name('code-signing.rotate');
    Route::post('/code-signing/timestamp', [CertificatesController::class, 'saveCodeSigningTimestamp'])->middleware('throttle:10,1')->name('code-signing.timestamp');
    Route::post('/mtls', [CertificatesController::class, 'updateMtls'])->middleware('throttle:10,1')->name('mtls');
});
