# Room calendar

Rooms > Calendar (`/admin/classrooms/calendar`) shows the week of every room at a glance and books a session in a room in under a minute. A session is anything you run in a room: a training, meeting, workshop, class or exam; a strict session is one whose room profile has strict mode (for example for exams, assessments or certification tests). It extends the room module: a booking is an ordinary `once` booked session, so the existing scheduler (`dms:classroom:tick`, every minute) turns it into a run, applies the room profile (strict mode included) at the start and takes it off at the end. Nothing new runs on the PCs and there is no agent change.

## What you see

- A status strip with every room: "Now: session until 10:30" or "Free until 14:00".
- A Monday to Sunday week grid. Hours run from 08:00 to 20:00 by default and grow when a session starts earlier or ends later. Each block shows the name, room, times and room profile.
- Strict-mode blocks (room profile with strict mode) have an amber color, a dashed left edge and a Strict badge, so they do not depend on color alone. A session that is running now has a green ring and a Running now badge.
- Recurring sessions (once, every day, every week) are expanded for the shown week with their end dates. A single occurrence that was cancelled is left out. A session that runs past midnight shows on both days.
- Under the grid the same week is listed day by day. Small screens show only this list.
- Previous week, This week, Next week, and a room filter (all rooms or one room).

Times are in the organization time zone (`APP_TIMEZONE`, the same zone the booking recurrence uses). Weeks start on Monday.

## Booking

Under the grid, "Book a session": Session or Strict session, room, date, start, end, room profile (strict profiles are listed first) and an optional name. Clicking an empty hour in the grid fills in the room, date and start time. A booking is one day and cannot run past midnight (book two parts).

- A strict session needs a room profile with strict mode. If none exists, "Create a standard strict profile" creates one with strict mode, USB storage blocked, messaging blocked, remote control and chat programs blocked (AnyDesk, TeamViewer, Discord, WhatsApp, Telegram, Skype) and a log off when it ends. Websites stay open because only your organization knows which sites are needed; edit the profile under Room profiles to limit them.
- Double booking: a booking that overlaps another session in the same room is refused and the other session is named. Tick "Book anyway" to book over it. Back-to-back bookings are not a clash.
- Maintenance: if a maintenance schedule (Protection > Maintenance) targets a PC of the room (all PCs, the PC itself or one of its groups) during the booking, the booking is made and a warning names the schedule. Power schedules are not checked.

## iCalendar

"Download this week as an iCalendar file (.ics)" gives the sessions of one room for the shown week: UTC times, CRLF lines, folded at 75 bytes, one event per session (strict-mode events are marked STRICT). It is a download for signed-in users, not a public feed: there are no tokens and no calendar link to share.

## Permissions

| Permission | Can do |
|---|---|
| View rooms | See the calendar, download the .ics |
| Manage rooms | Also book and create the standard strict profile |
| Host sessions in a room | Nothing here (it is for the live room console) |

## Good to know

- Booking writes the same audit record as adding a session on the Bookings page (`classroom.session.create`); a booking made over another one is marked in it.
- To cancel a booking use Bookings (Cancel this one, or Cancel series).
- Not tested on a real PC: the booked times start and stop strict mode through the existing room jobs, which are covered by the room tests; this page adds no new job.
