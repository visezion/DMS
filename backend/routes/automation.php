<?php

use App\Http\Controllers\Web\AutomationController;
use Illuminate\Support\Facades\Route;

/*
 | Automation: workflows, runs, approvals, the optional AI helpers and the legacy intelligence/remediation links. Required from routes/web.php.
 | automation.view: look. automation.edit: drafts and dry runs. automation.run: start/cancel runs and decide their approval steps.
 | automation.publish: publish, archive, pre-approve (pre-approval additionally needs platform.admin). ai.use: the AI helpers (propose only).
 | There is deliberately no API route and no AI path that publishes, runs or approves.
 */
Route::middleware('auth')->prefix('admin/automation')->name('admin.automation.')->group(function () {
    Route::get('/', [AutomationController::class, 'index'])->middleware('permission:automation.view')->name('index');
    Route::get('/runs', [AutomationController::class, 'runs'])->middleware('permission:automation.view')->name('runs');
    Route::get('/runs/{id}', [AutomationController::class, 'showRun'])->middleware('permission:automation.view')->name('runs.show');
    Route::post('/runs/{id}/cancel', [AutomationController::class, 'cancelRun'])->middleware('permission:automation.run')->name('runs.cancel');
    Route::post('/runs/{id}/{decision}', [AutomationController::class, 'decide'])->where('decision', 'approve|reject')->middleware('permission:automation.run')->name('runs.decide');

    Route::get('/workflows/new', [AutomationController::class, 'create'])->middleware('permission:automation.edit')->name('workflows.create');
    Route::post('/workflows', [AutomationController::class, 'store'])->middleware('permission:automation.edit')->name('workflows.store');
    Route::get('/workflows/{id}', [AutomationController::class, 'show'])->middleware('permission:automation.view')->name('workflows.show');
    Route::post('/workflows/{id}', [AutomationController::class, 'update'])->middleware('permission:automation.edit')->name('workflows.update');
    Route::post('/workflows/{id}/dry-run', [AutomationController::class, 'dryRun'])->middleware(['permission:automation.edit', 'throttle:30,1'])->name('workflows.dry-run');
    Route::post('/workflows/{id}/run', [AutomationController::class, 'run'])->middleware(['permission:automation.run', 'throttle:20,1'])->name('workflows.run');
    Route::post('/workflows/{id}/publish', [AutomationController::class, 'publish'])->middleware('permission:automation.publish')->name('workflows.publish');
    Route::post('/workflows/{id}/archive', [AutomationController::class, 'archive'])->middleware('permission:automation.publish')->name('workflows.archive');
    Route::post('/workflows/{id}/pre-approve', [AutomationController::class, 'preApprove'])->middleware('permission:automation.publish')->name('workflows.pre-approve');

    Route::get('/ai', [AutomationController::class, 'ai'])->middleware('permission:ai.use')->name('ai');
    Route::post('/ai/{feature}', [AutomationController::class, 'aiRun'])->where('feature', 'summarise-device|explain-patch-run|explain-run|ticket-reply|suggest-workflow')->middleware(['permission:ai.use', 'throttle:20,1'])->name('ai.run');

    Route::get('/legacy', [AutomationController::class, 'legacy'])->middleware('permission:automation.view')->name('legacy');
});
