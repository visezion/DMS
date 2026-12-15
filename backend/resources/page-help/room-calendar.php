<?php

return [
    'admin.classroom.calendar' => [
        'purpose' => 'Shows the week of every room at a glance, and books a session in a room in under a minute.',
        'actions' => [
            'Use Previous week, This week and Next week to move through time, and the Room list to look at one room or all rooms.',
            'Click an empty hour in the grid (needs Manage rooms) to fill the booking form with that room, date and start time.',
            'Book a session: choose Session or Strict session, room, date, start and end, the room profile and an optional name, then Book.',
            'If no strict profile exists, click Create a standard strict profile once, then book.',
            'Tick Book anyway only when you really want to book over another session in the same room.',
            'Download this week as an iCalendar file (.ics) to open it in a calendar app.',
        ],
        'sees' => [
            'A strip with every room: "Now: session until time" or "Free until time".',
            'The week grid, Monday to Sunday, with the working day hours (wider when a session starts earlier or ends later). Each block shows the name, room, times and room profile.',
            'Strict-mode blocks have an amber color, a dashed edge and a Strict badge. A session that is running now has a green ring and a Running now badge.',
            'The same week as a list under the grid, which is also what small screens show.',
        ],
        'know' => [
            'A booking is a one-time session. The existing scheduler starts it at the booked time (applying the room profile, strict mode included) and ends it at the end time; nothing extra runs.',
            'Double bookings in the same room are refused and the clashing session is shown. A maintenance window for the PCs of the room only gives a warning.',
            'Times are in the organization time zone. A booking cannot run past midnight.',
            'Permissions: Manage rooms or View rooms to see the calendar and download the iCalendar file; Manage rooms to book. There is no public calendar link.',
        ],
        'related' => [['Bookings', 'admin.classroom.timetable'], ['Room profiles', 'admin.classroom.profiles'], ['Rooms now', 'admin.classroom.index']],
    ],
];
