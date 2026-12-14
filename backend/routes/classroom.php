<?php

use App\Http\Controllers\Web\Classroom\ClassroomCalendarController;
use App\Http\Controllers\Web\Classroom\ClassroomController;
use Illuminate\Support\Facades\Route;

/*
 | Classroom and lab management. Required from routes/web.php (docs/strategy/CLASSROOM.md).
 | classroom.view: look at rooms, timetable, profiles and usage. classroom.teach: operate a room only while one of your own classes
 | is running in it (the controller checks the session's lecturer). classroom.manage: rooms, profiles, timetable, any room any time.
 | There is no student-facing route and no API route for the controls: only a signed-in person can lock, message, log off or end a class.
 */
Route::middleware('auth')->prefix('admin/classrooms')->name('admin.classroom.')->group(function () {
    Route::get('/', [ClassroomController::class, 'index'])->name('index');

    // Teacher console
    Route::get('/rooms/{roomId}', [ClassroomController::class, 'room'])->name('room');
    Route::get('/rooms/{roomId}/state', [ClassroomController::class, 'roomState'])->name('room.state');
    Route::post('/rooms/{roomId}/lock', [ClassroomController::class, 'lock'])->name('room.lock');
    Route::post('/rooms/{roomId}/unlock', [ClassroomController::class, 'unlock'])->name('room.unlock');
    Route::post('/rooms/{roomId}/message', [ClassroomController::class, 'message'])->name('room.message');
    Route::post('/rooms/{roomId}/logoff', [ClassroomController::class, 'logoff'])->name('room.logoff');
    Route::post('/rooms/{roomId}/power', [ClassroomController::class, 'power'])->name('room.power');
    Route::post('/rooms/{roomId}/end', [ClassroomController::class, 'endClass'])->name('room.end');

    // Management
    Route::get('/manage/rooms', [ClassroomController::class, 'rooms'])->name('rooms');
    Route::post('/manage/rooms', [ClassroomController::class, 'saveRoom'])->name('rooms.store');
    Route::post('/manage/rooms/{roomId}', [ClassroomController::class, 'saveRoom'])->name('rooms.update');
    Route::post('/manage/rooms/{roomId}/delete', [ClassroomController::class, 'deleteRoom'])->name('rooms.delete');

    Route::get('/manage/profiles', [ClassroomController::class, 'profiles'])->name('profiles');
    Route::post('/manage/profiles', [ClassroomController::class, 'saveProfile'])->name('profiles.store');
    Route::post('/manage/profiles/{profileId}', [ClassroomController::class, 'saveProfile'])->name('profiles.update');
    Route::post('/manage/profiles/{profileId}/delete', [ClassroomController::class, 'deleteProfile'])->name('profiles.delete');

    Route::get('/manage/timetable', [ClassroomController::class, 'timetable'])->name('timetable');
    Route::post('/manage/timetable', [ClassroomController::class, 'saveSession'])->name('timetable.store');
    Route::post('/manage/timetable/{sessionId}/cancel', [ClassroomController::class, 'cancelSession'])->name('timetable.cancel');
    Route::post('/manage/runs/{runId}/cancel', [ClassroomController::class, 'cancelRun'])->name('runs.cancel');

    // Room calendar: a week of every room, quick booking, iCalendar download of one room's week (view: classroom.view or manage; booking: classroom.manage)
    Route::get('/calendar', [ClassroomCalendarController::class, 'index'])->name('calendar');
    Route::post('/calendar/book', [ClassroomCalendarController::class, 'book'])->name('calendar.book');
    Route::post('/calendar/exam-profile', [ClassroomCalendarController::class, 'createExamProfile'])->name('calendar.exam-profile');
    Route::get('/calendar/rooms/{roomId}.ics', [ClassroomCalendarController::class, 'ics'])->whereUuid('roomId')->name('calendar.ics');

    Route::get('/usage', [ClassroomController::class, 'usage'])->name('usage');
});
