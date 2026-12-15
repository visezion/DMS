# Software usage: which licensed programs are really used

[Türkçe](SOFTWARE_USAGE.tr.md)

Organizations pay for programs such as SPSS, MATLAB, ArcGIS or Adobe by the seat. **Software usage** (menu: Software and updates) shows which of them are used, on how many PCs and for how long, so you can cut licenses you do not need. Nothing is uninstalled by DMS: it only shows you the numbers.

## What is collected

The agent (version 1.14.0 or newer) looks once a minute at the programs running in signed-in sessions. For each program file it counts minutes and launches per PC per day. It sends the totals about every hour to `POST /api/v1/device/usage-report` (device-authenticated like the other device endpoints, signed requests, rate limited).

- No user names, no command lines, no window titles. Only: PC, day, program path, product and publisher from the file's version information, minutes, launches.
- Programs inside the Windows folder, the DMS agent itself and processes without a readable path are left out.
- The values are cumulative totals for the PC's local day. The server replaces the row for the same PC, day and path (the path is compared without regard to letter case).
- The server refuses (422) a report with more than 7 days, more than 300 programs a day, a day older than 30 days or more than 1 day ahead, minutes outside 0 to 1440, or launches outside 0 to 100000.
- Usage is kept 400 days. `dms:software-usage:prune` deletes older rows every day.

PCs with an older agent report nothing. The page says so, and never lists such a PC as "installed but unused".

## Licensed programs

Permission **View software usage** (`software_usage.view`) opens the pages and the CSV export. **Manage software usage** (`software_usage.manage`) adds, changes and deletes licensed programs and sets the currency label. Super administrators get both.

A licensed program has:

- **Name** (unique).
- **Program file names**: one or more, for example `stats.exe`. Not case sensitive. A pasted path keeps only the file name.
- **Path text** (optional): count the file only when its folder path contains this text.
- **Installed software name** (optional): part of the name Windows lists the program under (from the software inventory). Needed to count installations.
- **Seats owned** and **cost per seat** (both optional) and notes. The currency is a free text label you set once on the Licensed programs page; DMS assumes none.

The **All programs** tab lists the programs used most (file, product, publisher, PCs, hours, launches). **Track as a licensed program** opens the form with the file name and product filled in.

## The numbers

For the chosen period (last 30, 90 or 365 days, ending today):

| Column | Meaning |
|---|---|
| Used on | PCs on which the program ran at least one minute (or was started) in the period |
| Total hours | all minutes of all PCs, divided by 60 |
| Peak PCs on one day | the most PCs that used the program on a single day |
| Installed on | PCs whose software inventory lists a name containing the installed software name. **Unknown** when no name is set or no PC has an inventory |
| Installed but unused | installed, reports usage, but did not use it in the period. **Unknown** when installations are unknown |
| Suggested seats | peak PCs on one day, scaled up by enrolled PCs divided by reporting PCs when only some PCs report, rounded up; "Not enough data" when no PC reports |
| Possible saving | (seats owned minus suggested seats) times cost per seat, when seats and cost are set and seats exceed the suggestion |

Suggested seats are a hint, not a promise. A program used on one day of the period only counts for that day; check semester peaks before you cut a license. The program page also shows PCs and hours per day with simple bars, the PCs that used it, and the PCs that have it installed but did not use it (each links to the PC page).

**Export CSV** downloads the licensed programs table for the chosen period.

The PC page has a panel **Programs used here (last 30 days)** with the ten programs with the most hours (needs `software_usage.view`).
