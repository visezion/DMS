# Room calendar

Classrooms > Calendar (`/admin/classrooms/calendar`) shows the week of every room at a glance and books an exam or a class in a room in under a minute. It extends the classroom module: a booking is an ordinary `once` timetable session, so the existing scheduler (`dms:classroom:tick`, every minute) turns it into a run, applies the lab profile (exam mode included) at the start and takes it off at the end. Nothing new runs on the PCs and there is no agent change.

## What you see

- A status strip with every room: "Now: class until 10:30" or "Free until 14:00".
- A Monday to Sunday week grid. Hours run from 08:00 to 20:00 by default and grow when a class starts earlier or ends later. Each block shows the name, room, times and lab profile.
- Exam blocks (lab profile with exam mode) have an amber color, a dashed left edge and an Exam badge, so they do not depend on color alone. A class that is running now has a green ring and a Running now badge.
- Recurring classes (once, every day, every week) are expanded for the shown week with their end dates. A single occurrence that was cancelled is left out. A class that runs past midnight shows on both days.
- Under the grid the same week is listed day by day. Small screens show only this list.
- Previous week, This week, Next week, and a room filter (all rooms or one room).

Times are in the organization time zone (`APP_TIMEZONE`, the same zone the timetable recurrence uses). Weeks start on Monday.

## Booking

Under the grid, "Book an exam or a class": Exam or Class, room, date, start, end, lab profile (exam profiles are listed first) and an optional name. Clicking an empty hour in the grid fills in the room, date and start time. A booking is one day and cannot run past midnight (book two parts).

- An exam needs a lab profile with exam mode. If none exists, "Create a standard exam profile" creates one with exam mode, USB storage blocked, messaging blocked, remote control and chat programs blocked (AnyDesk, TeamViewer, Discord, WhatsApp, Telegram, Skype) and a log off when it ends. Websites stay open because only your school knows its exam site; edit the profile under Lab profiles to limit them.
- Double booking: a booking that overlaps another class in the same room is refused and the other class is named. Tick "Book anyway" to book over it. Back-to-back bookings are not a clash.
- Maintenance: if a maintenance schedule (Protection > Maintenance) targets a PC of the room (all PCs, the PC itself or one of its groups) during the booking, the booking is made and a warning names the schedule. Power schedules are not checked.

## iCalendar

"Download this week as an iCalendar file (.ics)" gives the classes of one room for the shown week: UTC times, CRLF lines, folded at 75 bytes, one event per class (exam events are marked EXAM). It is a download for signed-in users, not a public feed: there are no tokens and no calendar link to share.

## Permissions

| Permission | Can do |
|---|---|
| View classrooms | See the calendar, download the .ics |
| Manage classrooms | Also book and create the standard exam profile |
| Teach in a classroom | Nothing here (it is for the live room console) |

## Good to know

- Booking writes the same audit record as adding a class on the Timetable page (`classroom.session.create`); a booking made over another one is marked in it.
- To cancel a booking use Timetable (Cancel this one, or Cancel series).
- Not tested on a real PC: the booked times start and stop exam mode through the existing classroom jobs, which are covered by the classroom tests; this page adds no new job.
