<?php

use App\Http\Controllers\Web\SettingsHubController;
use Illuminate\Support\Facades\Route;

/*
| The Settings hub: one page that lists every settings screen of every module (App\Support\Navigation\SettingsCatalog).
| /admin/settings itself stays the General settings page; this is /admin/settings/all. Required from routes/web.php.
| Any signed-in admin may open it; it only shows the entries that user can open.
*/
Route::middleware('auth')->get('/admin/settings/all', [SettingsHubController::class, 'index'])->name('admin.settings.all');
