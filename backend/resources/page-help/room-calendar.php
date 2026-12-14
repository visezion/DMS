<?php

return [
    'admin.classroom.calendar' => [
        'purpose' => 'Shows the week of every room at a glance, and books an exam or a class in a room in under a minute.',
        'actions' => [
            'Use Previous week, This week and Next week to move through time, and the Room list to look at one room or all rooms.',
            'Click an empty hour in the grid (needs Manage classrooms) to fill the booking form with that room, date and start time.',
            'Book an exam or a class: choose Exam or Class, room, date, start and end, the lab profile and an optional name, then Book.',
            'If no exam profile exists, click Create a standard exam profile once, then book.',
            'Tick Book anyway only when you really want to book over another class in the same room.',
            'Download this week as an iCalendar file (.ics) to open it in a calendar app.',
        ],
        'sees' => [
            'A strip with every room: "Now: class until time" or "Free until time".',
            'The week grid, Monday to Sunday, with the working day hours (wider when a class starts earlier or ends later). Each block shows the name, room, times and lab profile.',
            'Exam blocks have an amber color, a dashed edge and an Exam badge. A class that is running now has a green ring and a Running now badge.',
            'The same week as a list under the grid, which is also what small screens show.',
        ],
        'know' => [
            'A booking is a one-time class in the timetable. The existing scheduler starts it at the booked time (applying the lab profile, exam mode included) and ends it at the end time; nothing extra runs.',
            'Double bookings in the same room are refused and the clashing class is shown. A maintenance window for the PCs of the room only gives a warning.',
            'Times are in the organization time zone. A booking cannot run past midnight.',
            'Permissions: Manage classrooms or View classrooms to see the calendar and download the iCalendar file; Manage classrooms to book. There is no public calendar link.',
        ],
        'related' => [['Timetable', 'admin.classroom.timetable'], ['Lab profiles', 'admin.classroom.profiles'], ['Rooms now', 'admin.classroom.index']],
    ],
];
