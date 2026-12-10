<?php

use App\Http\Controllers\Web\Helpdesk\HelpdeskSettingsController;
use App\Http\Controllers\Web\Helpdesk\KnowledgeBaseController;
use App\Http\Controllers\Web\Helpdesk\SelfServiceController;
use App\Http\Controllers\Web\Helpdesk\TicketController;
use Illuminate\Support\Facades\Route;

/*
 | Helpdesk / ITSM-lite (docs/strategy/ASSETS_AND_HELPDESK.md). Required from routes/web.php.
 | helpdesk.view: tickets, knowledge base (published) and reports. helpdesk.work: create tickets, comment, move through the workflow,
 | take a ticket, attach files, link devices and articles. helpdesk.manage: assign to others, decide change approvals, SLA, automatic
 | tickets and the self-service form. kb.manage: write, publish and delete articles.
 | The public request form is outside `auth` on purpose; see SelfServiceController for how it is protected.
 */
Route::middleware('throttle:helpdesk-request')->group(function () {
    Route::get('/helpdesk/request/{token}', [SelfServiceController::class, 'show'])->where('token', '[A-Za-z0-9]{20,80}')->name('helpdesk.request');
    Route::post('/helpdesk/request/{token}', [SelfServiceController::class, 'submit'])->where('token', '[A-Za-z0-9]{20,80}')->name('helpdesk.request.submit');
});

Route::middleware('auth')->prefix('admin/helpdesk')->name('admin.helpdesk.')->group(function () {
    $id = '[0-9a-fA-F-]{36}';

    Route::get('/', [TicketController::class, 'index'])->middleware('permission:helpdesk.view')->name('index');
    // A bare /tickets used to answer 405 (only POST exists there): go to the ticket list instead.
    Route::get('/tickets', fn () => redirect()->route('admin.helpdesk.index'))->middleware('permission:helpdesk.view');
    Route::get('/tickets/new', [TicketController::class, 'create'])->middleware('permission:helpdesk.work')->name('create');
    Route::post('/tickets', [TicketController::class, 'store'])->middleware('permission:helpdesk.work')->name('store');
    Route::get('/tickets/{ticketId}', [TicketController::class, 'show'])->where('ticketId', $id)->middleware('permission:helpdesk.view')->name('show');
    Route::post('/tickets/{ticketId}', [TicketController::class, 'update'])->where('ticketId', $id)->middleware('permission:helpdesk.work')->name('update');
    Route::post('/tickets/{ticketId}/status', [TicketController::class, 'transition'])->where('ticketId', $id)->middleware('permission:helpdesk.work')->name('status');
    Route::post('/tickets/{ticketId}/comments', [TicketController::class, 'comment'])->where('ticketId', $id)->middleware('permission:helpdesk.work')->name('comment');
    Route::post('/tickets/{ticketId}/comments/{commentId}/publish', [TicketController::class, 'publishDraft'])->where(['ticketId' => $id, 'commentId' => $id])->middleware('permission:helpdesk.work')->name('comment.publish');
    Route::post('/tickets/{ticketId}/articles', [TicketController::class, 'linkArticle'])->where('ticketId', $id)->middleware('permission:helpdesk.work')->name('article.link');
    Route::post('/tickets/{ticketId}/articles/{articleId}/remove', [TicketController::class, 'unlinkArticle'])->where(['ticketId' => $id, 'articleId' => $id])->middleware('permission:helpdesk.work')->name('article.unlink');
    Route::post('/tickets/{ticketId}/attachments', [TicketController::class, 'attach'])->where('ticketId', $id)->middleware('permission:helpdesk.work')->name('attach');
    Route::get('/tickets/{ticketId}/attachments/{attachmentId}', [TicketController::class, 'download'])->where(['ticketId' => $id, 'attachmentId' => $id])->middleware('permission:helpdesk.view')->name('attachment');
    Route::post('/tickets/{ticketId}/approval', [TicketController::class, 'decide'])->where('ticketId', $id)->middleware('permission:helpdesk.manage')->name('approval');

    Route::get('/knowledge-base', [KnowledgeBaseController::class, 'index'])->middleware('permission:helpdesk.view')->name('kb');
    Route::get('/knowledge-base/new', [KnowledgeBaseController::class, 'create'])->middleware('permission:kb.manage')->name('kb.create');
    Route::post('/knowledge-base', [KnowledgeBaseController::class, 'store'])->middleware('permission:kb.manage')->name('kb.store');
    Route::get('/knowledge-base/{articleId}/edit', [KnowledgeBaseController::class, 'edit'])->where('articleId', $id)->middleware('permission:kb.manage')->name('kb.edit');
    Route::post('/knowledge-base/{articleId}', [KnowledgeBaseController::class, 'update'])->where('articleId', $id)->middleware('permission:kb.manage')->name('kb.update');
    Route::post('/knowledge-base/{articleId}/delete', [KnowledgeBaseController::class, 'destroy'])->where('articleId', $id)->middleware('permission:kb.manage')->name('kb.delete');
    Route::get('/knowledge-base/{slug}', [KnowledgeBaseController::class, 'show'])->where('slug', '[a-z0-9-]{1,200}')->middleware('permission:helpdesk.view')->name('kb.show');

    Route::get('/reports', [HelpdeskSettingsController::class, 'reports'])->middleware('permission:helpdesk.view')->name('reports');
    Route::get('/settings', [HelpdeskSettingsController::class, 'settings'])->middleware('permission:helpdesk.manage')->name('settings');
    Route::post('/settings/sla', [HelpdeskSettingsController::class, 'saveSla'])->middleware('permission:helpdesk.manage')->name('settings.sla');
    Route::post('/settings/automatic', [HelpdeskSettingsController::class, 'saveAuto'])->middleware('permission:helpdesk.manage')->name('settings.auto');
    Route::post('/settings/self-service', [HelpdeskSettingsController::class, 'saveSelfService'])->middleware('permission:helpdesk.manage')->name('settings.self');
});
