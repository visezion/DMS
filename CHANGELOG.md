# Changelog

Releases of the DMS platform (server, dashboard, agent, protection engine and Windows sign-in package, released together).
Versions follow [Semantic Versioning](https://semver.org): `MAJOR.MINOR.PATCH`. A tag `vX.Y.Z` is a stable release; a tag
with a suffix (`v1.0.0-rc.1`) is a pre-release and is never installed by `install.sh --ref latest` or `dmsctl upgrade`.
How a release is made: [docs/RELEASING.md](docs/RELEASING.md). The Windows agent keeps its own build number (shown in the
dashboard); the platform version below is what you install and upgrade.

The release workflow copies the section of a version into its GitHub release, so every release needs a section here.

## [Unreleased]

## [0.17.0] - 2027-01-02

### Changed and fixed

- **An integration whose saved secret cannot be decrypted no longer breaks its form.** After a database is restored onto
  a server with another application key, saving that integration answered with an error page. The unreadable secret now
  counts as not set (it is logged once and kept as it is), the form asks for it again and saves. The same applies to SNMP
  credentials. The backup recipient format message is now translated.
- **Limited roles see only what they may use.** An end-to-end test signed in as read-only, helpdesk and empty roles.
  Buttons, links and forms that lead to an action the role lacks are now hidden or read-only (the server already refused
  them; no data was at risk): Enroll, Re-enroll, Delete, New policy, Create group, Agent delivery, the Security score link
  and others, in both views. A user who is disabled while signed in is signed out at the next click with "Account is
  disabled." instead of "Access denied" on every page. The 403 page no longer adds a bare "Forbidden". The "View users and
  roles" and "Change users and roles" permissions say in the role editor that they are Super Admin only, which is how
  they always worked. The public request form and the sign-in page follow the browser language on a first visit.
- **Server upgrades no longer fill the disk.** `dmsctl upgrade` first checks that the shared folder and Docker's folder
  have at least 5 GB free (`DMS_UPGRADE_MIN_FREE_GB`; it removes unused image layers and old build cache before it gives
  up, and changes nothing when there is still not enough). After a successful upgrade it removes untagged image layers and
  build cache older than a week, and it keeps the newest 10 pre-upgrade database dumps (`DMS_UPGRADE_KEEP_DUMPS`;
  `dmsctl backup` archives are never deleted). Container logs are rotated (10 MB, 5 files per container). The health
  check after an upgrade now also loads the sign-in page, so an upgrade whose pages fail is rolled back. `dmsctl upgrade
  --branch` now also works on a server that was installed from one release tag. nginx no longer shows its version.
- **Long package imports and imaging files no longer fail while they still run.** The queue gave a job to a second worker
  after 90 seconds, which then marked an import or an imaging file failed although the first worker finished it. Jobs
  are now only handed on after 65 minutes (longer than the longest job).
- **Queue and scheduler containers give their files back to the web server.** A daily log file those containers created
  first belonged to root, and the dashboard could then no longer write its log.
- **Faster Overview page on large sites.** New database indexes for the job counts and the audit log per day.
- **Turkish on pages with real data.** Date labels such as the hourly sign-in chart were only translated for November and
  December, and times such as "last seen 2 weeks ago" only up to days; every month and every unit is now translated.
  A crawl of every page in Turkish also found English text on maintenance schedules (page help and the schedule
  sentence), the recovery answer page, Updates runs, Imaging, remote sessions, disk usage bars and the start page; all
  of it is translated now.
- **Modern view: one selected row in the Software menu.** On Imaging pages the menu card could mark two rows as
  selected, and the browser then skipped the page animation with a console error.
- **One unreadable secret setting no longer resets the other settings.** Only that setting falls back to its default.
- **Agent 1.15.13.** A program that writes a lot of error output (DISM, msiexec, PowerShell) can no longer hang a job, and
  the BitLocker drive, the time zone and the time servers of a policy are checked before they are used in a command.
- **Relay gateway:** the server certificate must name the server, as the agent already required.
- **Laravel 12.78** (security fix for an operator injection in whereRelation, wherePivot and whereNot; DMS did not use
  the affected form).
- **Microsoft UWF actions only for PCs that have UWF.** The Microsoft UWF group of the action list is no longer offered for
  PCs whose Windows edition has no UWF (Pro, Home) or that never reported their edition. On the Computers list it appears
  once a ticked PC has UWF (or "all matching devices" is chosen) and disappears again when none does; on a PC page it is
  only there for such a PC. The server still skips PCs UWF cannot serve.

## [0.16.0] - 2026-12-29

### Changed and fixed

- **Microsoft UWF actions on the Computers page.** The "What should the selected PCs do?" list has a new Microsoft UWF
  group: "UWF: set up and freeze C:" (the same settings as the policy "Microsoft UWF: Freeze C:", for one-off use
  without a policy), UWF freeze now or at the next restart, and UWF unfreeze now or at the next restart. PCs that UWF
  cannot serve are skipped and listed on the review page before anything is sent: editions without UWF, PCs that DMS
  Native Protection protects, and (for freeze and unfreeze) PCs where UWF is not set up yet. The PC page's UWF card has a
  "Set up UWF now" button. On a PC where the UWF feature is off, the first setup turns it on and reports that a restart
  is needed; restart the PC and run the setup again. Not tested on a real Windows Education or Enterprise PC yet.

- **Microsoft UWF on the PC page.** A PC whose Windows edition has UWF (Enterprise, Education, IoT) and that nothing
  protects yet now says so and tells you to assign the policy "Microsoft UWF: Freeze C:" (UWF needs almost no extra disk
  space, unlike DMS Native Protection). A PC with no active protection type is no longer offered Refreeze, maintenance or
  discard, which had nothing to act on. A PC that UWF already protects can no longer get DMS Native Protection on top:
  the install is refused (`other_provider_active`) on the page, in batches and through the API, because with UWF on
  everything the install writes would be thrown away at the next restart; its page no longer shows the Native
  Protection health card. The older "Lab Non-Persistent: Enable UWF" preset is now "Older UWF setup (agent only)",
  says to use the engine preset instead and never both, and also keeps `C:\ProgramData\DMS\Agent\state`. Checked
  with tests and on reported UWF states; real UWF on a Windows Education PC is not tested yet.

- **Command Center page removed; its board is the Overview and its Fleet orbit is on Groups.** In Modern view the Overview
  window shows the board that was the Command Center (areas, server resources, needs attention, the control graph around
  the DMS core, the fleet map, the jobs, health and fleet console and the live activity stream) as glass that follows the
  Glass slider, with Fleet orbit and Export report buttons; it reads its numbers again every minute. The Fleet orbit (every
  PC around DMS, one sector per device group, with the Selected and Groups panels and Find a PC) now opens the modern
  Groups page. The Glass slider moved to the account menu (Modern view only), the modern home links and the brand mark
  open the Overview, and `/admin/command-center` redirects to the Overview. The classic Overview and Groups pages are
  unchanged.
- **Agent Delivery: no SHA256 column.** The Agent Releases table no longer shows the long SHA256 of each installer.
- **Modern view: the Overview is one board without repeats.** The board now shows areas and quick actions, server
  resources, what needs attention, the control graph, the fleet map (with fleet health and a scope-by-group filter),
  device authentication, security posture, scheduled power, job run activity, a Jobs / Health / Devices console and the
  live activity stream, each number once; the classic Overview blocks are hidden in Modern view only.
- **Modern view: Getting started is a transit map.** Required steps are stations on the main route and optional steps
  branch off as side routes; the line is lit up to the first required step that is not done. A big number and one tick
  per required step show the progress, Next up opens the next step, and the step panel beside the map has the same Go
  and Skip actions as the classic checklist plus Previous step and Next step.
- **Modern view is black-and-white.** Every Modern view page (and classic pages shown in it) now uses only white and
  grays; color stays only on status marks: green for done or online, amber for a warning, red for a failure or offline.
  The organization's brand colors still apply to the classic view, the sign-in page, e-mails and printed labels. The
  classic view is unchanged.
- **Modern view: every Settings page has its own design.** General is a mixing desk (posture meters, rack panels, channel
  strips with switches and faders, an unsaved-changes bar, the kill switch under a hazard guard that still asks for the
  password and phrase); Organization is a passport that updates as you type; Branding is a brand book (a specimen sheet
  and live previews of the sign-in screen, browser tab, e-mails, printed labels, classic view and modern desktop, each
  lighting up when a change reaches it); Integrations is a patch bay with a hub, cables, a crosspoint routing matrix and a signal
  log; Certificates and trust is a keyring with day gauges; Backups and recovery is a snapshot stack over a timeline with
  a schedule dial; Health check is a vital-signs monitor; Configuration history is a version tape with a red and green
  diff; Users is a badge wall; Roles are keycards; with several tenants the SaaS dashboard is a city skyline and SaaS
  tenants a departures board (these two were seen only in static renders, as they need multi-tenant mode). All forms,
  fields, routes and confirmations are the existing ones; the classic pages are unchanged. Checked in
  screenshots with the demo data (mostly empty states); phone widths and populated certificate and backup lists were not
  looked at.
- **Integrations open after a server key change.** When the saved secrets of an integration were encrypted with another
  server key (for example a database restored on another server), the Integrations pages no longer fail with an error:
  the list opens, the edit form asks for the secrets again, and nothing is deleted. Running such an integration still
  stops with a clear message until the secrets are entered again.
- **Fixes from a browser test of every page (Modern view).** Devices: the status chips and the online ring count every
  device that matches the search, not only the 20 on the page. Overview: the hero and the Areas list no longer repeat the
  device, job and power counts of the control graph, the group scope list filters the fleet map squares as well as the
  health ring, and the activity stream names common actions (notes, users, roles, groups, sign-in policy, setup steps)
  instead of showing their stored keys. Documentation: Ctrl+K opens only the handbook search, not also the command
  palette. Roles: the Create Role tab hides the keycards again. Notes: a search keeps the notebook size. Integrations: an
  integration whose last test failed counts as needing attention. Certificates: the six keys fit on one row and the link
  says Show details. Getting started: Skip and Undo skip reopen the same card. Groups: Find a PC says when nothing
  matches, and the orbit hides its group names on narrow screens. Menus are almost solid so the page no longer shows
  through. Configuration history: version 1 no longer offers Diff to previous (it compared the version with itself).
  Backups: the "no key yet" mark of the endpoint list is translated.
- **Modern view: liquid glass.** The Modern view now runs on one liquid glass kit (large-title pages, inset glass cards,
  capsule buttons, segmented tabs, glass form fields, inset-list tables and spring-opening menus), so even pages without
  a design of their own match, and almost every page has its own app layout: Devices (a roster of glass cards, the
  device page as an object view), Groups, Enroll devices (a guided installer), Branch relays (a map) and Power
  schedules, Imaging (the image bay and its sub-pages), Printing (the Print Room and its sub-pages), Directory (a
  contacts app) and Windows sign-in (five small apps), Local admin passwords, Endpoint Intelligence (one stage dial,
  Approvals as a card deck), Workstation Protection (status strip, fleet shelf, machine bay), Software packages (an
  app-store shelf), Policies (a rules deck), Jobs, Updates and Agent delivery, Application control, Group Policy (a
  different layout per page), Assets and Software usage, Helpdesk and Rooms, Network (a topology map), Remote support,
  Profile, security keys, Endpoint file backup and Automation. The pages, forms, buttons and permissions are the same as
  in the classic view. Docs, the in-dashboard Docs page and the page help describe the new layouts, in English and
  Turkish.
- **Modern view fixes.** The hover tray of a device card no longer hides the PC name; the menu card no longer adds
  rows without an icon or repeats the page tabs on Updates; the square dark band behind page titles (the fill of the
  entrance animation) is gone; the pinned Save and reply bars are no longer see-through over the form text; Asset pages
  show their title once; winget packages no longer show "Latest latest"; the directory shows one Add person button;
  Turkish translations that conflicted between files now agree; Application control no longer shows "6 PCS"; the
  people search keeps the unit filter; room seats sort A2 before A10; Group Policy pages are no longer 719 px wide on
  phones; WMI filter and settings-list titles no longer show a literal &quot;.
- **GUI test round 9 fixes (every page clicked through in English and Turkish, Modern and Classic, desktop and phone).**
  Sticky action bars no longer jump away when a button on them is pressed, so the first click on Lock screens and Unlock
  in a room console works; package icons now show (the card image asked for JSON, so it always fell back to a letter);
  the sign-in captcha draws its characters as strokes, so the answer is no longer readable as text in the image; switches
  are black and white and the Settings switch no longer covers its label; a typed password on Schedule a patch run is
  always checked; the temporary admin rights form no longer lies over the request list; two rooms can no longer have the
  same name; the room conflict message and the floor plan use your time zone; the printer preview no longer says port
  9100 for every port; a refused print profile import shows as an error with its reasons; the Getting started banner shows
  only on the step's page; error pages are black and white; Settings shows Integrations as its title; searches with no
  result say so instead of "nothing yet"; policy forms scroll to their error; headings use sentence case; "(s)" plurals
  and many missing Turkish texts are fixed. After the re-test: the room console's button bar is solid again (a card
  style made it see-through, so its text lay over the PC tiles); the remote sessions "Open now" filter shows only open
  sessions; Bookings puts each session under the day it starts on in your time zone; the temporary admin rights form
  is solid; Documentation, switch read times, remote session steps, update notes and the drivers page read fully in
  Turkish; Users and Roles buttons use sentence case.

### Added

- **DMS Desktop (new, optional).** A small Windows program (`desktop/`) that shows the DMS dashboard in its own window,
  in the modern view, instead of a browser tab. WinForms with the Microsoft Edge WebView2 control (free, part of Windows 10/11),
  built by `desktop/build-desktop.ps1` into one self-contained exe, in English and Turkish. It asks for the server address on
  first start (Ctrl+Shift+S changes it; nothing is hard-coded), keeps the sign-in session, opens links to other sites in the
  default browser, never accepts a bad TLS certificate, and shows a Retry / Change server page when the server cannot be
  reached. Its title bar follows the Windows dark or light mode (also when it is switched while the app is open; checked
  in dark mode), and it has no menu bar: server address, reload, back, forward and zoom are in the window menu (the icon
  at the top left, or Alt+Space). 65 unit tests and a self-test that renders the sign-in page. Not yet tried by hand: the
  first-start dialog, the window menu, the keyboard shortcuts, light mode and the link hand-off. The exe is unsigned, so
  SmartScreen warns and Smart App Control blocks it.
- **Wallpaper in Settings, Branding, saved for everyone.** The wallpaper of the modern view, the Command Center and the
  sign-in pages is now one server setting (the painting, Golden hour, Night lake, or an uploaded PNG, JPEG or WebP picture
  of at most 25 MB, kept exactly as uploaded and shown whole, never enlarged). Replacing or removing the picture deletes
  the old file. The Command Center menu keeps only the Glass slider and links to Branding for super admins. Pictures that
  were kept in each browser before are not moved to the server; upload the picture again in Branding.
- **Menus in Settings, Branding.** The dock of app icons is now icons only by default (the name shows beside the icon you
  point at); Branding can make it open on hover as before. The menu of the open app can be always open (the default),
  a slim column of icons, or a column that opens on hover. Desktop only; on phones and tablets the menu stays a drawer.
- **Sign-in page redesign: a lock screen.** A large clock with a greeting and the date over the Branding wallpaper (the
  picture moves slightly with the pointer), and a glass panel with the brand, floating-label e-mail and password fields,
  show password, a Caps Lock warning, the captcha, single sign-on and the language. The theme picker and the progress
  pop-up are gone. Signing in, captcha, single sign-on, passkeys and two-step codes work exactly as before; the two-step
  and registration pages use the same wallpaper.
- **Power schedules, Modern view: a 24 hour dial.** One glowing ring per schedule from its wake-up to its shutdown, a
  moving now hand, weekday chips that redraw the dial, and a details card with Open, Edit and the energy settings.
- **Inventory and assets, Modern view: the stockroom.** A glass cabinet of drawers (devices, hardware, software,
  deployment, register, licenses, planning, reports, data freshness) with block-stack counts and pull-open trays, and
  Open all drawers. The classic page is unchanged.
- **Asset reports, Modern view: reports on your desk.** Printed report sheets with a headline number and a
  self-drawing chart each (register, kinds, warranty, age, license stamps) and a Print the desk button.
- **Enroll devices, Modern view: motion.** Panels rise in, the three install steps light up in turn with a drawn
  connector, the installer has a pairing pulse and the copy buttons confirm with a pop. Reduced motion turns it off.
- **Documentation, Modern view: a docs reader.** Folding contents that remember what you have read, a reading progress
  bar, an On this page outline, copy-link buttons on every heading, Previous and Next, and a search palette (/ or
  Ctrl+K) that marks the matches in the results and the article. The classic page is unchanged.
- **Admin notes, Modern view: a glass notebook.** A notebook of clear glass on the desk, so the wallpaper shows through: the contents on the left page, the open
  note written in place on the right page, pinned notes as edge tabs with a ribbon bookmark, a page-turn animation, New page
  for a fresh sheet, and Tear out this page (asks first) to delete. The classic page is unchanged.
- **Groups page, Modern view: orbits.** Every group is a small solar system instead of a table row: its PCs are dots on up to
  three slowly turning rings, lit while the PC is online (hover a dot for its name), with the number of PCs in the core and +N
  past 60. Each card shows how many PCs are online, the policies and packages, Open group, and a menu with Manage members and
  Delete (asks first). The number cards became one line of glass chips with the PCs online now; search, filter capsules and
  sort sit on one line. The classic page is unchanged.
- **Modern view: no search bar at the foot of the window.** Pages end with their own content; the search in the top bar
  and Ctrl K still open the quick search. The Automation tab bar now floats at the foot of the window.
- **Software packages page, Modern view.** Every package appears once, as a card with its latest version, versions,
  deployments and last update, Open Package, and Delete in the card menu (it presses the package's own Delete form, so the
  same confirmation appears, now in Turkish too and only once). The Popular row and the classic cards that repeated the
  same packages are gone, Featured appears only from six packages, the type capsules and the page actions share one row,
  and the menu card is the only menu of Software and updates (Policy catalog and Policy categories were added to it, the
  icon rail inside the window that repeated it is gone). Delete confirmations with a data-confirm-message no longer ask
  twice anywhere.
- **Modern view: glass that follows the Glass slider.** Each page window is the same see-through smoky glass as the
  Command Center windows (the wallpaper stays sharp behind it at Clear); its panels and fields add no darker tint, and
  the old navy panels of the classic dark theme (Enroll devices, Groups, Policies, Categories, Catalog) and the bright
  blue action buttons are gone. The dock, the menu card and the top bar pieces are very clear glass. The Glass slider (now
  in the account menu) frosts all of them together. Pop-up menus, help panels and the quick search stay smoked glass.
- **New sign-in look.** The sign-in, two-step and registration pages are now a frosted glass card over the painting
  (shipped with DMS), with a glossy glass DMS badge, a lock-screen clock, pill buttons and a gentle entrance; an error shakes
  once (no motion when the system asks for less). Every field, single sign-on, passkey, captcha and two-step step works exactly
  as before, and the pages read better for screen readers (labels tied to fields, errors announced).
- **Modern view.** A **Modern view** button in the top bar (and in the account and phone menus) turns the dashboard into a
  desktop, without changing what any page does: Thomas Cole's painting *The Consummation of Empire* (1836, public domain, shipped
  with DMS so nothing loads from outside; a sharp 2560 px copy, and a 3840 px copy on high-DPI and very wide screens) as the wallpaper, or the Golden hour, Night lake or own picture chosen in Command Center;
  the top bar as separate floating glass pieces (the brand, the breadcrumb, a live clock, a long search, the tray buttons and
  the account) with the wallpaper between them; a clear-glass dock capsule of white icons on the left
  whose icons open each app's home screen (pointing at the dock widens it with a spring to show the names, never the long
  sub-page lists), and
  beside the window the open app's menu card, always open like the Areas card of Command Center, with the app's pages, their
  counts and the sub-pages of the open page (a page's own tab bar is hidden when it only repeats the card). Icons are white
  glyphs on clear glass, color stays only where it means something (status, charts); and each page as one dark see-through
  glass window
  with a title bar (A- and A+ change the text size, the window button makes it full width, both kept in the browser; the page
  scrolls inside the window and never shows in the clear strip behind the top bar) and a search
  bar at its foot that opens the quick search. Inside the window every menu group is its own app with its own title style and menu
  place, all in the same colorless clear white glass (color is left only in small status dots, severity text and warning
  lines), and the title bar shows the app's icon and name: Devices has toolbar tabs across the top, Workstation
  Protection a centered switch, Software and updates an icon rail with labels, Security its menu on the right, Automation a
  floating tab bar at the bottom, Rooms and network a row of tiles, and People and support (a mail-style list), Records and help
  (a serif library) and Settings (colored icon squares) their own sidebars. A page's number tiles become one status line, its sections flat panels with monospace details, consoles
  and tinted callouts that read on any picture. Each app also has its own home screen, so no two look alike: Overview
  is a fleet desk (workspaces, a greeting with online and needs-attention counts, the fleet around the DMS core, a job activity
  chart, a security, jobs and logs panel with a gauge, the needs-attention list and quick tiles), Devices a wall of glowing PC
  tiles that is the whole page (the title, search, filters and page numbers are in the wall, and each screen has a menu with
  Details, Re-enroll, Delete, Force Delete and Quick Edit, so the device list below is not repeated), Rooms and network a floor plan with seat dots, Workstation Protection a vault of rings, Security a radar with a live
  feed, Software an app store with a big search, Automation a flow canvas, People and support a three-pane inbox, Records a
  timeline and Settings a set of preference tiles; the classic sections stay below them. An animation layer moves everything:
  pages turn in and out in depth, panels rise and tiles pop in, every click sends a burst of light from the pointer, folds open
  and close smoothly, dialogs and the quick search pop in and numbers count up. Each app has its own page transition (Devices
  sweeps in like screens powering on, Protection opens like a vault door, Software fans its cards in, Security sweeps like a
  radar, Automation flows left to right, People slides its panes in, Rooms drops its tiles, Records unrolls, Settings fades
  in, Overview zooms from the desktop); pages follow the menu (down the dock from below, up from above, sideways inside one
  app) while the dock highlight, the menu card row and the window title glide along; buttons answer by type (shine, lift,
  icon spin, a shake on delete). The window opens with a short animation once per browser tab, page changes slide
  the content while the window title and the highlight in the dock and the app menu glide to their new place, so it feels like
  one app (browsers without view transitions just load the page; reduced motion turns animation off); menu pages are fetched when
  the pointer rests on their link, so they open at once; and phones and tablets
  keep the drawer menu. Modern view always uses the dark theme. The classic view is unchanged and stays the default; the choice is
  kept per browser, and **Classic view** in the same place (or in Command Center) switches back. Command Center gets the painting
  as a fourth wallpaper.
- **Command Center (test version).** A **Command Center** button on the Overview opens `/admin/command-center`: the Overview's live
  numbers in a dark full-screen layout with a night landscape drawn in the page (no image files, fonts or scripts from outside).
  It has a greeting with the state of DMS; a control graph with DMS in the middle and one node per area (devices online, job success
  over 7 days, policy compliance, security score, power schedules, server health), each with its state and a link; a fleet map with
  one square per device (online, offline, waiting to enroll, quarantined) that opens the device; a console with the latest job runs,
  the last health check and a fleet summary; the activity stream; what the server itself has in use (processor load and memory on
  Linux servers, disk everywhere; "not available" otherwise); what needs attention; and a search bar for devices, people, groups and
  software. It reads the same data with the same permissions as the Overview, refreshes every minute, changes nothing, and works on
  narrow screens and in Turkish. Classic view goes back to the Overview, which is unchanged. The windows are smoky frosted
  glass over a wallpaper: Golden hour (default), Night lake, or a picture of your own, which is kept at full quality (the file
  as chosen, in the browser's IndexedDB; only pictures larger than 7680 px are scaled down) and only in the browser (never
  uploaded), and is drawn whole and never enlarged, over a soft blurred copy of itself where it does not fill the screen. Around the DMS core, an orbit shows each managed PC as a small dot on a slowly turning ring,
  sorted by device group (hover a dot for its name and group, select it to open the device). Console sounds (soft retro
  blips) are off until you switch them on with Sounds; the choice is kept in the browser.
  A second view, **Fleet orbit** (the circle icon in the left rail), opens in the same page with an animation, nothing is
  loaded: every PC around DMS in one sector per device group (the nine largest groups; the rest together as Other groups,
  PCs in no group last), each group's name and online count beside it. Select a PC to see its status, group, last check-in,
  operating system and agent version without leaving the page, or a group to see its PCs; Find a PC dims the others. The
  address gets #orbit, so Back and bookmarks work. Shown to people who may read devices.

## [0.15.0] - 2026-12-17

### Added

- **Join a computer to the domain from DMS.** The card **Join a computer to the domain** on the Windows sign-in service page can now join an
  enrolled computer without anyone going to it: choose the computer and, if you like, the OU for a new computer account, and press **Join to the
  domain**. The domain controller prepares an offline domain join for the computer's name; DMS hands it out once, encrypted to a one-time key
  of that computer (agent 1.15.11), so no domain password and no readable join data cross the network. The agent joins and restarts the computer
  about a minute later. Computers that are already joined, protected by DMS Freeze, have an older agent or a name the domain cannot use are
  listed with the reason. The USB-kit join now also gets its data encrypted on agent 1.15.11. The computer must reach the domain controller as its
  DNS server after the restart. Tested on 2026-12-17 on a Windows 11 24H2 PC (agent 1.15.11) with a lab Samba 4.19 domain controller:
  the PC joined into the chosen OU, restarted, applied a GPO linked to that OU, and a domain user signed in; it then left the domain
  through DMS (domain_leave) and its account was removed. Not tested yet: a PC that already has an account in another OU, and the USB-kit
  join with agent 1.15.11.
- **Video tutorials in the Docs.** Docs has a new **Video tutorials** section with 45 narrated tours (two to four minutes each), one per menu page and grouped like the menu: a player, and next to it the list with each video's title and what you will learn. **Open this page** goes to the page the video covers, and `#video-<id>` in the address opens one video directly. The help panel of a page (the question mark next to its title) now has a **Watch the video** link when that page has a video. The videos are about 720 MB, so they are not in git: copy the MP4 files into `storage/app/tutorials` on the server (on a Docker install `<install folder>/shared/storage/app/tutorials`, or set `DMS_TUTORIALS_PATH`). Until a file is there the section says how to add it and lists that video as not on this server. They stream only to signed-in people, with seeking (HTTP range requests), and only for the 45 known names. The narration is in English (recorded on a demo server with made-up data); the titles, descriptions and the section are in Turkish and English.

### Fixed

- **USB-kit domain join on PostgreSQL.** The result of a domain join that does not belong to a re-image (a USB-kit PC, or a join from DMS)
  was answered with an error 500 on every try, because the server looked up a deployment with an empty id; the PC kept the result in its
  outbox and the job stayed open. Agent 1.15.11 also writes the join data in the file format djoin expects (UTF-16 with its byte order mark);
  agent 1.15.10 and older made djoin answer "The provisioning data is not valid: 0x57".
- **DNS policy "automatic" on a DHCP network card.** Resetting a card's DNS to automatic (also when a DNS policy is removed) was always
  reported as not compliant, because the agent counted the servers the network's DHCP hands out as static ones. Agent 1.15.12 reads the
  card's own static DNS setting instead, and resets it with the Windows DNS client.

### Changed

- **A new Overview page.** The Overview (`/admin`) now reads top to bottom: a header with today's date, **Refresh** and **Export report** (a CSV file with the same numbers: counts and fixed labels only, never names typed by people); a strip that says how many items need attention and names each one with a link (or that nothing does); six tiles (managed devices with how many joined in the last 30 days, online, offline, active jobs, policy compliance, security score), each opening the list it counts; **Fleet health and compliance** (a donut with the total in the middle, a one-line summary, a legend that opens the matching device list, and a group scope); **Job run activity** (stacked bars per day for 7 days with gridlines, the success rate of those days beside it, and an accessible table); **Security posture** (the security score as a gauge, the latest command signing key and rejected replay attempts); **Needs attention** with a button per item; **Quick actions**; **System health** (the problems of the last health check, with the healthy and skipped checks folded under Show more, and branch relays); **Scheduled power**; and short tables for **Recently active devices**, **Latest job runs** (job type, package and PC instead of the raw job id) and **Recent activity** (readable sentences; the agents' own job acknowledgements and results are left out, and a task that repeats is one row with a count), plus **Audit events**. Every number is live, read from the database and the DMS services when the page opens; a panel with nothing to show says so instead of inventing a figure. Offline now matches the Devices page filter (quarantined PCs are counted on their own). Narrow cards rearrange themselves (the legend goes under the donut, the success rate under the chart). Available in Turkish and English; no external images, fonts or scripts are used.

### Security

- **Guzzle 7.19.1.** The HTTP client the server uses for outgoing requests is updated from 7.17.5 to 7.19.1 (and PSR-7 to 2.13.8)
  for advisory GHSA-jxpx-53gf-mvvw (a `Proxy` request header could be used as the HTTP proxy on CLI application servers).

## [0.14.0] - 2026-12-16

### Added

- **Wake-on-LAN readiness for power schedules.** Scheduled wake-ups now work without anyone touching the PC. The new **Wake-up readiness**
  table on a power schedule (and a panel on the PC page) shows, per PC, whether the network card may wake it, whether Fast Startup is off, what the
  BIOS says, and the last wake DMS really saw. **Check** only reads; **Prepare** and **Undo** (password) set the network card and Fast Startup and,
  if you tick the box, switch Wake-on-LAN on in the BIOS of Dell, HP and Lenovo business PCs through the vendor's own interface (only Wake-on-LAN and
  the one power-saving switch that blocks it). Every other PC needs Wake-on-LAN switched on in the BIOS once by hand; the table shows which PCs those
  are. An optional **BIOS administrator password** is stored encrypted, never shown again, and sent to each PC sealed to that PC's own key
  (`dms-bios-v1`); it never appears in job records after the result, audit records or logs. Needs agent 1.15.0.
- **One wake relay per network.** When a shutdown would turn off every online PC of a network, one PC (a PC marked **Wake relay for its network**
  first, else the most recently seen) stays on to send the wake-up signal. Option **Keep one PC on per network as the wake relay** (on by default)
  per schedule; the schedule page shows the relay of each network or says plainly that there is none.
- **Proof of wake.** After every scheduled wake the tick records per PC **Woke up** (it checked in) or **Did not wake up** after 30 minutes, with a
  plain hint. Wake-on-LAN counts as verified only after a real wake.
- **Diagnose this PC.** A new panel on the device page answers "why is this PC not working?" in one click. The PC checks
  itself (disk space, pending restart, the DMS and Windows services it needs, whether it can reach the DMS server, the most
  frequent errors in its System and Application event logs, the agent's own recent warnings) and DMS adds what the server
  knows (last seen, failed jobs, protection and application control state, printing). The result is a list of findings,
  worst first, each with a plain next step: for example a program that fails with a side-by-side error is missing its
  Visual C++ runtime. Nothing on the PC is changed. Every text is stripped of passwords, tokens and keys before it leaves
  the PC. Needs agent 1.14.0; an offline PC or an older agent gets the server's part at once with the reason. The last 10
  diagnoses per PC are kept. New permission `devices.diagnose`; requests are audited.
- **Health check: a self-test after every upgrade.** Settings, Health check tests the server (database, pending
  migrations, scheduler and queue, storage, command signing, the agent release file, the engine release, backups, disk
  space) and one test PC you choose (online, answers a diagnosis within five minutes, no critical findings). It runs by
  itself once after every upgrade and every day, and with Run now. Overview shows a warning when a check failed and a quiet
  "Health check passed" line otherwise. Getting started has an optional step for it. Command `dms:health-check`.
- **Software usage (license metering).** Agents 1.14.0 and newer note once a minute which programs run in signed-in
  sessions and report minutes and launches per program and day once an hour (no user names, command lines or window
  titles). On the new Software usage page you list the programs you pay for (file name such as `stats.exe`, seats, cost
  per seat) and see for 30, 90 or 365 days how many PCs used each one, the hours, the busiest day, the PCs where it is
  installed but unused, the suggested number of seats and the possible saving. An All programs tab, a program page, a CSV
  export and a panel on the PC page. DMS never uninstalls anything by itself. Usage is kept 400 days. New permissions
  `software_usage.view` and `software_usage.manage`.
- **Power schedules.** Wake lab PCs before the first class and shut them down after the last one, per room (group) or PC,
  on chosen weekdays, with holidays and a time zone. A PC with someone signed in is left on by default; a PC that is in a
  running class, maintenance window, update run, image deployment or blackout period is left alone. Wake-up uses Wake-on-LAN through another
  online PC on the same network and says so when there is none. Each run keeps the result per PC, and the list shows an
  estimate of the energy saved from the watts per PC you enter (an estimate, never presented as measured). Creating,
  enabling, Run shutdown now and Wake now ask for your password and are audited. New permissions `power.view` and
  `power.manage`. The "Recurring power schedule" policy preset stays, but power schedules are the better choice.
- **Room calendar.** Classrooms has a Calendar tab: the week of every room or one room, with exam classes marked and the
  running class highlighted, and per room "Now: ... until ..." or "Free until ...". Book an exam or a class in under a
  minute (click an empty hour); the booking is a one-time timetable class, so exam mode starts and stops by itself. A
  booking over another class in the same room is refused unless you tick Book anyway; a maintenance window over the
  room's PCs gives a warning. If there is no exam profile, one click creates a standard one. A room's week can be
  downloaded as an `.ics` calendar file.
- **Agent 1.14.0** has the `collect_diagnostics` job and the program usage meter (state in `ProgramData\DMS\usage`,
  readable by SYSTEM and Administrators only, never able to stop the service). An agent built without an explicit version
  now reports 1.14.0 instead of 1.0.0, the upload form needs a version number the agent can report, and
  `dms:agent:release build` refuses numbers below 1.14.0.
- **Getting started: a setup checklist with a production sign-off.** A new page under Overview lists every step to do
  before DMS is used for real, in the order that works, in four parts: secure the server (HTTPS, two-step sign-in, a
  second administrator, recent backups, background services), connect your organization (name, user directory, Windows
  domain, email), prepare the PCs (agent, first PC, groups) and deliver software and settings (packages, policies,
  protection engine, printing). Every step is checked against the real state each time, never ticked by hand, and has a
  button to the page that does it; a bar on that page leads back. Steps can be skipped and brought back. Once every
  required step is done an admin ticks "This system is ready for production" (audited); if a required step breaks later
  the page and the Overview banner say so. A banner on Overview leads to the checklist until the system is confirmed
  ready; "Skip setup for now" hides it for that admin and the page stays in the menu. Server steps are the operator's in
  multi-tenant mode. The old `/admin/getting-started` address, which only opened the docs, is now this page.
- **The Engine updates page sets itself up.** The DMS server now builds the Workstation Protection engine itself from
  the engine source it ships with, signs its programs with the server's own code-signing certificate, registers it as a
  release and makes it active: within a few minutes after an install or `dmsctl upgrade`, without anyone opening the
  page. An engine package uploaded by hand stays active; a newer server build then waits as a draft with a "Use the new
  engine" button. The page leads with one card: building, ready (with Install on PCs), or what went wrong with Try
  again and the technical details. Filters, the kernel driver notice and registering a package by hand are folded away.
  A failed automatic build is not retried for six hours (the button retries at once). A server build has no kernel
  driver. Building or activating installs nothing on a PC.
- **Agent code signing.** The DMS server creates its own code-signing certificate (RSA 3072, valid 10 years, private key
  encrypted like the agent trust root and never sent anywhere) and signs the DMS programs of every agent it builds: on
  Ubuntu servers with osslsigncode 2.16 (built from its pinned source in the server image), on Windows servers with
  PowerShell. Runtime files keep Microsoft's own signature. Agent delivery shows "Signed by" with the thumbprint, or
  "Unsigned", for each build. Agent 1.14.0 trusts the certificate on the PC for code signing only (Trusted Publishers and
  Trusted Root, public part only). The PC accepts only the certificate the server names: self-signed, not a certificate
  authority, code signing only, at most 11 years. Only the server itself can send that job: the Jobs API, re-runs,
  remediation and autonomous response are refused. After a certificate replacement a PC removes the old certificate once
  it runs an agent signed with the new one, and uninstalling the agent removes it. Settings, Certificates and trust has an
  Agent code signing card: thumbprint, valid until, PCs that trust it, Replace (password confirmation, audited) and an
  optional HTTPS timestamp server. Your own certificate gives a verified publisher on your PCs and tamper evidence; it does
  **not** improve SmartScreen or antivirus reputation, which needs a bought public certificate. GitHub release zips stay
  unsigned, and no signing key ever goes to GitHub. An independent security review was done before release and its
  findings are fixed.
- **The Docs page is fully Turkish.** The Operations Runbook, Architecture, Functions Guide and Docs Maintenance Policy have
  Turkish copies (`*.tr.md`), shown in Turkish mode without the "English reference" note. Commands, file names and code
  stay as written. A test fails when an English guide changes without its Turkish copy, and the server image ships both.
- **Shared printers with a space in the share name** (for example `\\server\Front Desk`) can be listed and added from a
  print server. Needs agent 1.13.1 or newer (1.14.0 in this release); a PC with an older agent skips only that printer,
  says why on its page, and keeps its other printers.
- The backend tests run in parallel (`php artisan test --parallel`): a full run takes about 7 minutes instead of 22. The
  test runner (paratest) is a development tool and is not installed on servers.

### Changed

- **Devices as cards or a list.** Two buttons next to Search on Devices switch between the device cards and a compact list (hostname, OS,
  status, agent version, last check-in, Details and a menu for Re-enroll, Delete and Force Delete). The choice is kept in the browser.
- **Network tile shows the working adapter.** On a device page the Network tile shows how many adapters are connected and the name and
  address of the one that is up with a real IPv4 address. Before, it showed the first two addresses of any adapter, often the 169.254 or
  fe80 address of an unplugged one.
- **Windows logo on the device page.** The overview at the top of a device page shows the Windows logo on its left, as the device cards do.
- **DMS Native Protection (experimental) is clearer to install and to watch.** A Windows Pro or Education PC that has the protection engine
  but not Windows UWF now reads **Ready for DMS Native Protection** (check it, then install) instead of "This PC cannot be protected yet"; it
  still counts under Needs attention because it is not protected. While an install runs, the PC page shows the percent, the phase in plain
  words, when the PC last reported and how long the install has been running, with a note after 15 minutes without a report. The install
  card states the disk rule (about 1.7 times the space Windows uses now) and warns when the adapter that carries the DMS traffic looks like a
  VPN, because such a PC stays offline in DMS after each protected restart until someone signs in.
- **A protected PC whose engine is not working is no longer shown as plainly Protected.** It shows as Error with a red warning, and counts
  under Needs attention, when the protection engine has not been running for 10 minutes, when the clean disk for the next restart has not been
  ready for 10 minutes (both are normal for a moment after every restart), or when the last restart did not reset the PC (it started in a disk
  an earlier session had used). The PC page also says when the agent restarted a stopped
  engine, or could not.
- **The agent restarts a stopped protection engine.** When the DMS Freeze service is installed with an automatic start but has been stopped
  for 90 seconds, the agent starts it (at most once every 10 minutes and 3 times per agent run) and reports the outcome. It never stops or
  reconfigures the engine, and it waits while DMS itself installs, upgrades or removes the engine. Agent 1.15.4, engine 0.7.3-preview.
- **Native Protection pre-check.** The convert time estimate is calibrated to a measured run (1.6 minutes per GB used plus 10, about 90
  minutes for 50 GB). The space rule no longer counts the page, hibernation and swap files, which are not captured. Windows Home is a
  warning ("not verified on Home yet") instead of a blocker, because Microsoft's native-boot documentation excludes no edition. ARM64 is
  documented as not supported.
- **Re-enroll says what it does.** The confirmation now says plainly that DMS stops managing the PC and that the agent install command must
  be run again on it, as administrator, before it reappears.
- The dashboard and docs now read as general-purpose for any organization, not only schools. Classrooms are Rooms,
  classes are sessions, lecturers are hosts, students are users or participants, the timetable is bookings and exam
  mode is strict mode. Routes, permissions, tables and agent fields are unchanged.
- All English text in the dashboard uses American spelling (organization, license, color, behavior, enrollment,
  canceled). A test keeps the British forms from coming back. Stored values and names are unchanged.
- The agent build form now requires agent version 1.14.0 or newer.
- **The package page is easier to use.** It shows totals (successful, failed and waiting installs), and each version in
  plain words: the installer, its switches, what DMS checks to know it is installed, and how it is removed. "Install on
  PCs" asks one question (one PC, a group or every PC) with a search box; the rest is under "More options". "Add a
  version" starts from the newest version, has one field per setting (silent switches with ready-made choices for the
  common installers, MSI options, product code, winget ID, ZIP folder, uninstall command) instead of JSON, lets you drop
  the file on the page, checks its size before sending, shows a progress bar and shows each mistake next to its field.
  The JSON boxes are still there under "Advanced"; a plain field wins over the same JSON key. "Install history" shows
  where each install went and how many PCs succeeded or failed, with a link to the details. Turkish throughout.
- **Cleaner pages.** The large summary box at the top of most pages is gone; the few facts only it showed moved into the
  page (for example the certificate mode, the AI status, the warning share on Security hardening). **Policies** is one
  searchable list with status filters and shows which groups and PCs each policy reaches; creating a policy starts from a
  searchable preset gallery. **Power schedules** shows the energy estimate with its settings on top, four colored totals
  (schedules, PCs, scheduled days, next action) and one table of schedules with an actions menu; the hourly "Today" strip
  was dropped. The **Docs** page uses the full width. **Getting started** leaves the sidebar once every step is done and
  comes back if a step breaks. Long Turkish button text wraps on phones. Enroll devices keeps its earlier layout.

### Fixed

- **Security: Symfony 7.4.27.** The Symfony components are updated from 7.4.26 to 7.4.27 for CVE-2026-149621 (a redirect could
  take its host from the kept query string), published on 2026-12-16.
- **Building the agent or the engine on a small server could make it stop answering.** MSBuild and the C# compiler kept server
  processes running after a build (about 750 MB); the next build on a 4 GB test server then swapped until the server stopped
  answering for about 30 minutes. Every build now switches those servers off.
- **The protection engine could stay stopped for a whole session after a restart.** Found on a real Windows 11 Pro PC after it was powered
  off by hand: the DMS Freeze service did its slow start-up work (attaching its state, switching its state junctions) before it connected to
  the Windows service manager, timed out (events 7009 and 7000) and stayed stopped, so the clean disk for the next restart was never
  prepared. The service now reports started at once and does that work afterwards. The agent waits (at most 2 minutes) for the engine's
  ready signal before it opens its own state files, and reports `engine_not_ready_at_agent_start` if the engine never became ready.
- **A restart after a missed session did not reset the PC.** When the engine missed a session, the next restart started the same disk again,
  so changes from that session survived one more restart. The engine now detects it (it counts the starts in that disk's own System event
  log, and remembers which disk each session used), reports `boot.child_reused` and raises a `frozen_child_reused` warning; the dashboard shows
  "Last restart did not reset this PC" until a clean restart.
- **The reused-disk check stayed unknown on a real PC.** Found on TESTPC after a refreeze: `boot.child_reused` was missing from the report.
  The event-log read ran before the rotation with a 20 second limit inside a 20 second budget, so a slow read on a just-started disk was
  dropped as "unknown". The engine now reads the log after the rotation (45 second limit, tried again at the next upkeeps), and counting
  starts one minute before the disk was prepared, so a disk started a few seconds after it was prepared is counted correctly. Every frozen
  engine start logs one `Session stamp:` line with the disk, its preparation time, the start count (or why it could not be read, with the
  `wevtutil` exit code and the start of its error), the boot id and the result. Engine 0.7.4-preview.
- **About 25 `state_commit_failed` warnings after every start of a protected PC.** The engine tried to commit its state files on the VHDX
  provider, whose state folders are links into the host volume and already kept. It no longer commits those; if files really cannot be
  committed, one warning per pass names them all.
- **"The engine reported an unexpected failure" on every protected PC of an http server.** Found on TESTPC: the agent's own warning that it
  kept the recovery key on the PC (the DMS address is not https) was sent as `internal_error`, so the PC page explained it as an engine
  failure. Agent 1.15.5 sends it as `recovery_key_withheld`, and the server reads the warning of older agents the same way; the PC page now
  says it is not a failure and what to do (move DMS to https).
- **A policy made from a preset had no rule.** Found while testing on TESTPC: the preset gallery on Policies filled in only the name, the
  slug and the category, so "Disable Control Panel" was created with no version and did nothing until the same preset was picked again on
  the policy page. Creating from a preset now opens the new policy with the preset's rule filled in, ready to choose where it goes and
  publish. Start blank still returns to the list.
- **A job sent together with an agent update failed with "The operation was canceled."** Found on the CIU laptop: an agent update and a
  DMS Freeze engine install arrived at the same check-in, the update restarted the agent in the middle of the install, and the install was
  reported as failed (sent again on its own, it worked). Agent 1.15.7 does not start the other jobs of that check-in once an update is
  staged: they stay waiting and are delivered again to the new agent. A job that the agent's own stop cuts off is reported as interrupted
  with a plain message, or sent again automatically when it never started.
- **Maintenance still failed on DMS Native Protection with "'C:\ProgramData\DMS\Agent\state' is a link".** Found on TESTPC: the engine
  makes the agent state folder a junction into the host volume so that it survives the frozen restarts, and the agent refused to keep its
  maintenance state behind it. Agent 1.15.9 accepts that one link only when the engine reports the folder as kept across restarts, the link
  points to a local fixed disk, an administrator owns it, and only administrators can change the link and its target. Any other link on
  the path is still refused. When the agent refuses a link, the job result names the condition that failed. (1.15.7 still refused it on
  TESTPC because .NET reads that junction’s target as "Volume{guid}\..." without a prefix; 1.15.8 then showed that the link itself had
  inherited the C:\ProgramData rule that lets standard users write to it.)
- **Recovery boot (once) did not say that the way back needs someone at the PC.** Found on TESTPC: the original Windows (recovery
  system) has the DMS agent and engine services disabled on purpose, so DMS cannot reach the PC there and cannot send the restart that
  returns it to the protected disk. The review page and the runbook now say so: someone has to restart the PC locally (at the PC or
  through Remote Desktop). A PC that goes silent within 30 minutes after a recovery boot now reads "Offline: probably running the recovery
  system" on its protection page, with that advice, instead of "Switch the PC on". The Docs page, page help and runbook also list freeze and
  maintenance as tested on hardware.
- **Security: standard users could re-aim the agent state junction on DMS Native Protection.** Found on TESTPC: the junction the engine
  makes inherits the C:\ProgramData rule that lets Users write data and attributes to a folder, which is what Windows checks to re-aim or
  remove a junction. Agent 1.15.9 locks the junction’s own permissions to SYSTEM and Administrators (Users keep read access) before it
  reads where the junction points, so the folder it checks is the folder it writes to. The folder it points to is not changed. The agent
  also requires the folders that hold the junction (C:\ProgramData\DMS and C:\ProgramData\DMS\Agent) to be owned by administrators
  with no one else able to swap their entries, and the junction to point to the engine’s agent\state folder.
- **Protection commands could run twice on DMS Native Protection.** Found on TESTPC: for the same reason the agent could not write its
  command journal, so a repeated restart, notification, Wake-on-LAN or engine install command was not recognized as a repeat. Agent 1.15.9
  writes the journal there again.
- **Maintenance could never start on a PC protected by DMS Native Protection (or the DMS driver provider).** Found on TESTPC: the agent
  refused with "the agent state directory is not excluded from the write filter", a check that only fits Windows UWF. These providers keep
  the agent and engine state through links into the host volume instead, so engine 0.7.5-preview reports those folders
  (`exclusions.durable_paths_current`, additive; the server ignores it) and agent 1.15.6 accepts its maintenance state when it is inside one.
  Older engines do not send the list, so maintenance stays refused there until the engine is updated.
- **"Remove application control from this PC" did not stay removed.** Found on TESTPC: the removal was sent, but the policy was still
  assigned to the PC, so DMS deployed it again, and the message said to unassign the policy without saying where (the application control
  pages have no unassign). Remove now also takes the policy assigned to this PC off it. A policy that reaches the PC through a group stays
  (other PCs of the group need it) and the message names that group and what to do.
- **Deleting a policy from its own page showed "404 Not Found".** The policy was deleted, but the page went back to the deleted policy. It now
  returns to Policies with "Policy deleted." Found while testing on the test server.
- **A failed agent install said "completed" and closed its window.** Found on the CIU laptop: the agent was downloaded four times but never
  enrolled, and nothing showed why. The install script now checks that the agent files are still there after unpacking (an antivirus can
  remove them), treats a failed service install as a failure, keeps the window open with the reason, and writes a log of every run to
  `C:\ProgramData\DMS\Diagnostics\agent-install-*.log`. When Microsoft Defender blocked agent files it lists the detection and the files; it
  only reads Defender's history and never changes Defender. When Windows App Control refuses to start the agent (the CIU laptop's
  case: An Application Control policy has blocked this file), it names the blocking policy from the Code Integrity log and the Smart App
  Control state, and says what to do for an old DMS lockdown, Smart App Control or an organization policy; it changes no policy itself.
  The output of the service install is now kept in the log too. Verified on the CIU laptop: it named Smart App Control (policy
  VerifiedAndReputableDesktop, state On) as the blocker. The agent itself is not yet installed there. With Smart App Control on, the
  installer now stops before it writes a setting, downloads the agent or stops an installed agent, and says how to switch it off; in
  evaluation it installs but warns that Windows may switch it on later (the agent would then stop at the next restart).
- **A PC reinstalled against another DMS server never appeared.** Found on BIM-VICTOR: the agent kept the device id of an old install (in
  `device-id.txt` and the machine variable `DMS_DEVICE_ID`), the new server answered 401 `unknown_device`, and the agent only enrolled again on
  404. Agent 1.15.2 enrolls again on either answer, but only when a fresh enrollment token is on the PC, so a server mistake can never erase a
  working identity. The `device-id.txt` file now wins over the variable (a Windows service keeps the variable it got at boot, so it could bring an
  old identity back after a restart), and dropping an identity also clears the machine variable. Not yet verified on a real PC.
- **Wake-up readiness said "No wired card found" on every PC.** Found on TESTPC: agent 1.15.0 asked Windows for two adapter
  properties that only exist as PowerShell display names (MacAddress, MediaConnectionState), so listing the network cards failed
  and Check and Prepare could not see or set the card. Agent 1.15.1 reads PermanentAddress and MediaConnectState, and a property
  that a Windows version lacks no longer fails the whole list. Not yet verified on TESTPC.
- **A schedule never shut down a PC that was alone in its network.** Found on TESTPC: as the schedule's only PC in 172.16.43.0/24 it was kept
  on as "wake relay" at every shutdown, although there was no other PC for it to wake, so the schedule did nothing. A relay is now kept only
  when the schedule has another PC in that network (also one that is already off). A lone PC is shut down, and the schedule page says in red
  that nothing is left on to wake it.
- **A shutdown that kept a PC on as wake relay showed only "0 sent".** The run summary on Power schedules and on the schedule page
  now also says how many PCs were kept on as wake relay.
- **A wake-up right after a confirmed shutdown said "The PC is already on".** Found on TESTPC: the wake ran 7 minutes after a confirmed shutdown,
  but the PC's last check-in was still inside the offline threshold. A PC whose confirmed shutdown is at or after its last check-in is now treated as
  off and gets the Wake-on-LAN signal.
- **Times on servers whose organization time zone is not UTC.** DMS reads stored times in the organization's time zone,
  but several parts wrote UTC times: on a server set to Europe/Athens a timetable class was stored two hours off, so the
  room calendar drew it at the wrong time and the classroom scheduler never started it; maintenance windows and power
  schedules had the same risk. Every time is now converted to the organization's time zone when it is stored or used in
  a query. Found on the test server with a real booking. Classes saved before this fix on such a server keep their wrong
  time: open the Timetable and save them again.
- **A class whose lab profile could not be sent looked as if it was running.** When building one PC's profile job failed,
  the class still showed as running, nothing reached the PCs and no error was recorded. Each PC of the room now shows
  "failed" with the reason, and the other PCs still get their profile.
- **The live room console still showed "profile active" or "locked" after a class ended.** PCs report their state only
  during a class, so the revert and unlock at the end were never shown. A successful apply, revert, lock or unlock now
  updates the console at once.
- **Diagnose: the 55 second job limit is now exact.** When a slow section and the job limit ended at the same moment, the
  sections after it could still run past the limit.
- `dms:agent:release push --device=<host name>` failed on PostgreSQL ("invalid input syntax for type uuid"); a host name
  and a device id both work now.
- **"413 Request Entity Too Large" when uploading a package file over 100 MB.** DMS accepts package files up to 1 GB, but
  the web server (nginx, and Caddy on Windows) and PHP stopped at 100 MB. Only the package upload addresses (a new package
  version, the PaperCut client) now accept up to 1 GB; every other address keeps the 100 MB limit. Existing plain nginx
  setups (deploy/nginx/dms.conf) need the new upload block and PHP `upload_max_filesize = 1024M`, `post_max_size = 1100M`.
- **Errors after every upgrade.** A new server container started without its configuration cache, so every request in the
  first minute (an open browser tab, the health check) failed with "No application encryption key" or "database.sqlite
  does not exist". The container now builds the cache before it takes requests, also after a restore or a restart.
- **Paper tray stayed empty for printers that report their trays as job input bins** (for example Xerox). Print profiles
  now list those trays under Paper tray. No agent update needed.
- An invalid rule of a dynamic group is shown under the rule field. Note messages name the field ("The note title field is
  required."). The autonomy forms have labels tied to their fields.
- A winget install whose MSI fails (0x8A150049, for example error 1603) now says so on the job page: the installer's exit
  code and log path are in the output, with the usual causes. Before, it only said "The output below shows its reason".

### Tested

- On the Ubuntu test server (Docker, PostgreSQL): before the upgrade fix, recreating the app container gave 187 failed
  requests in 40 seconds; after it, none. Backup and restore round trip: a value written after the backup was gone after
  the restore and every count matched. Two real agent builds on the server were signed, and 7 of 7 DMS programs in each
  verified against the server's certificate. Paper tray listed the trays read from the real Xerox printer. All 56 sidebar
  pages opened without an error in English and Turkish.
- 3014 automated backend tests and 1688 agent tests pass.
- On TESTPC (Windows 11 Pro 26100, protected with DMS Native Protection): the 0.7.3 start fix works (the service starts at once, is ready in
  about 11 seconds and its pipe answers in about 21 seconds). Thaw, the engine 0.7.3 install while thawed, the agent 1.15.4 update and the
  refreeze into a fresh disk all worked; the PC then read Protected with the next disk ready. Diagnose this PC passed. In the frozen session
  a winget install (Everything), a registry policy (Disable Control Panel, compliant), the wake-up readiness check and Sync printers worked;
  removing the policy's assignment removed the registry value. Patch scan, network discovery, Notify users (delivered to 1 of 1
  session) and an App Control audit policy (deployed with CiTool, no restart) worked in the frozen session. **Freeze works on hardware:** after a Restart from the protection page the PC
  started from the other clean disk (child B, next disk ready, `child_reused` false) and the program installed in the frozen session was gone
  from its software list, while the 25 programs installed before the freeze were still there.
  Engine 0.7.4 and agent 1.15.5 were then put on the same PC through thaw, engine install, agent update and refreeze: the engine logged
  its `Session stamp:` line (one start since preparation, not reused), the frozen session logged no `state_commit_failed` (one is still
  logged in the short transition session of a refreeze), and the PC page shows the withheld recovery key as "Not a failure".
- **Maintenance works on hardware** (TESTPC, engine 0.7.5, agent 1.15.9): a maintenance window with one task (install Everything) restarted
  into the thawed session, installed the program (installer hash verified), returned the PC to frozen and verified protection again, in
  about 10 minutes. Everything was still installed after the first frozen start (child A) and after one more restart (child B, not reused).
  Agents 1.15.7 and 1.15.8 were refused on the way (see Fixed); each refusal now names its reason. The engine's restart loop guard (at most
  4 automatic restarts an hour) held back a thaw restart after many test restarts, and the protection page's Restart action restarted the
  PC anyway. An agent update pushed while the PC was frozen applied, then was gone after the next restart, as a frozen session should be.
- **Recovery boot (once) works on hardware** (TESTPC): the PC started the original Windows once. DMS could not reach it there, because the
  DMS agent is disabled in the original Windows on purpose (see Fixed). After a local restart it came back on the protected disk: frozen,
  a fresh disk (not reused), next disk ready, Protected.

### Not tested yet

- Agent 1.14.0 installing the certificate on a real PC, and Windows showing the signed agent as valid there.
- A shared printer with a space in its name on a real PC.
- Choosing a tray under Paper tray and applying it on the printer (the menu itself is tested).
- Restoring a backup onto a different server.
- From 0.13.0: the default printer for a standard user, printer settings after a restart, removing every profile, and a
  live PaperCut server.
- DMS Native Protection on real PCs: the restart of a stopped engine by the agent and the reused-disk detection (engine 0.7.4) are tested
  only with automated tests. Uninstall, Install from image, and Windows Education or Home are not tested on hardware yet.
  The locked state junction was tested on TESTPC only; the native (driver) provider’s junction is tested only with automated tests.

## [0.13.0] - 2026-12-14

### Added

- **Print profiles: printer settings, a default printer and PaperCut for groups and PCs** (Printing, Print profiles). A
  profile holds printers with their settings, a default printer and the PaperCut client behaviour, and is given to groups
  and PCs. Settings: colour, two-sided, paper size, orientation, collate, quality, pages per sheet, paper tray, paper type,
  up to 20 vendor options, and optionally a whole PrintTicket as the base (uploaded, or read from a PC). Presets Save
  paper, Standard, Draft and Photo fill the settings in one click. "Leave as it is" means DMS does not touch that setting.
  The default printer is set once (people may change it) or again at every sign-in. When profiles disagree, one rule
  decides: a profile given to the PC itself wins over a group profile, then the higher priority, then the name. The
  profile page and the PC page say which profile set each value and why, and how to change the winner. Profiles can be
  duplicated, and exported and imported as JSON between servers (no secrets; the import shows a preview first).
  Settings apply to printers DMS installed itself (IPP and TCP/IP). A shared printer of a print server keeps the settings
  of the print server, and the page says so. People can still change settings for one print job: DMS sets the defaults,
  it does not lock them. Needs **agent 1.13.0 or newer** (the agent build form suggests and requires at least 1.13.0). A
  PC with an older agent still gets its printers, without settings or default printer, and the page says its agent is too
  old.
- **Read options from a PC.** In a profile, Advanced, "Read options from a PC" runs a read-only `print_capture` job and
  fills the menus with exactly the trays, paper types and vendor options that printer offers. "Use this PC's current
  settings" saves them as a PrintTicket. An uploaded PrintTicket (`.xml`, at most 256 KB) is read with a safe XML parser:
  no DOCTYPE or entities, Print Schema elements only. Uploaded and captured PrintTickets have a list with delete (audited).
- **Easier printers.** Paste a printer address (`http://server:631/printers/queue`, `ipp://`, `ipps://` or
  `\\server\queue`) and DMS fills in the rest. Give many printers to a group at once (password confirmation above 25 PCs).
  Import queues straight into a group. The printer form offers the queue names of the print server.
- **Shared printers of Windows and Samba print servers.** A print server lists its shared printers from the DMS server
  (`smbclient`; an optional account is stored encrypted and its password is written only to a temporary file that only
  DMS can read) and adds the ones you tick as printers. Nothing is ticked by default.
- **PaperCut end to end.** Printing, PaperCut client: upload your own PaperCut client files (DMS never ships them), give
  them to groups, and DMS installs the client and writes its settings (server address and port). A print profile can use
  another PaperCut server or turn the client off. One health list on the overview, the client page and a checklist shows
  the connector, the client upload, the groups, the installs, the client settings per PC and printers in error. Each PC
  page has a PaperCut block.
- **Printing overview:** every sync status number opens the PCs behind it with the reason per printer.
- **Group page redesign:** summary tiles and real tabs (PCs, Software, Policies, Printing, Advanced), lists before the add
  forms, every package field labelled, the Kiosk Lockdown Bundle and the agent policy under Advanced. A dynamic group is
  made in one step on the Groups page.
- **Quick search (Ctrl K)** also finds PCs by host name or serial number and helpdesk tickets by number or subject, only
  those you may open. New workflow has a Start from an example list. A workflow page says which devices a run would use
  and warns when more devices match than the workflow limit allows.

### Fixed

- **A rule-based directory group could not be saved in Turkish.** Some menus sent the Turkish word instead of the value.
  Every menu now sends its value; an automated test checks every page for menu options without one.
- **Event-triggered automation workflows opened with a server error.** The page loaded a class that does not exist.
- **Re-running a group install added the package twice.** The group page then showed two rows, and removing the package
  uninstalled it twice on every PC. A re-run of one PC (also of the PaperCut client install) now counts for that PC, and
  the newest run wins, so a failed first try no longer stays "failed" after the re-run worked.
- **Forms:** the temporary administrator, LAPS and endpoint backup forms keep what you typed after an error. Every error
  shows under its field with a red border, also in the dark theme, named as the form names the field. A relay address
  error shows only at the relay that was edited.
- **Dates** show as year-month-day and 24-hour time everywhere (they followed the browser language and day and month
  could be confused).
- **Printing:** printer names are compared without regard to upper and lower case. The profile import preview checks every
  value before anything is created. An `http://` address is converted the same way as in the quick add. Saving a print
  server returns to Print servers. A printer that a profile set before keeps that value until a profile chooses another
  one (documented).
- **Helpdesk:** a new ticket refuses a requester that is neither a directory person nor an e-mail address.
- **Autonomy:** the simulation says Blocked by policy when the policy blocks every proposed action.
- **Directory:** a failed LDAP test says whether the server could not be reached or refused the bind account. Rule fields
  have plain names.
- **Backups:** Back up now is refused while no encryption key exists, and a repository DMS cannot use is explained.
- **Relays:** a relay address must start with `https://`, and revoked relays can be removed (audited).
- **Classrooms:** a timetable without an organization time zone uses the browser's time zone and warns that repeating
  classes move by one hour when daylight saving time changes.
- **Phones:** language, theme and security score are in the account menu; no page scrolls sideways at 400 pixels.
- Error pages follow your theme. Wide tab bars fade at the edge and scroll the open tab into view.

### Security

- **Secrets are no longer kept in the session after a failed save.** To refill a form, Laravel keeps the typed values in
  the session for the next page. Integration passwords, keys and tokens and backup credential values were kept there too
  (never shown on a page). They are now left out; an automated test checks every secret field of every connector.

### Tested

- Every dashboard page was tested in a browser, in English and Turkish, light and dark theme, and at phone width, and
  every fix was tested again. 2934 automated backend tests pass.
- On a Windows PC through a DMS server on Ubuntu (agent 1.13.0): an IPP printer installed from a profile; settings
  applied and read back from the PC (black and white, two-sided, tray 2 as a vendor option, an uploaded landscape
  PrintTicket); Read options from a PC; two profiles that disagree (the PC's own profile won, priority decided between
  group profiles, the pages explained it); deleting a profile fell back to the next one; the PaperCut client installed
  through a group and its settings written; the 100 shared printers of a Windows print server listed and one added.

### Not tested yet

- The default printer for a standard (non-administrator) user at sign-in, set once and at every sign-in, and a shared
  printer of a print server appearing for that user.
- Settings put back after a restart (a frozen PC).
- Removing every profile from a PC: printers and the default-printer task removed.
- The PaperCut connector against a live PaperCut server (health and username check need the customer's keys).

## [0.12.1] - 2026-12-13

### Fixed

- **"Enable Remote Desktop" turned Remote Desktop on, but no one could connect.** The catalog policy only set the registry
  value. On a PC whose network is Public (the Windows default for a new network), Windows Firewall dropped every connection
  to port 3389, so the PC looked switched off from the network. The policy now uses a new rule type, Remote Desktop
  (`remote_desktop`): the agent turns Remote Desktop on and adds two Windows Firewall rules, "DMS Remote Desktop (TCP-In)" and
  "(UDP-In)", for the port the PC really uses, on every network type, but only from the PC's own subnet. To allow your admin
  network instead, change `allow_from` (IP addresses, CIDR blocks or ranges; "any" is refused). Removing the policy turns
  Remote Desktop off and deletes the two rules. A Group Policy that turns Remote Desktop off is reported, not overridden.
  The policy check every 30 minutes puts Remote Desktop and the rules back when they were changed on the PC. Tested on a
  Windows PC on a Public network: before, the connection timed out; after, the PC answered Remote Desktop from the same
  subnet, and after removal it was closed again. Needs the agent of this release; an older agent reports the rule as not
  supported and changes nothing.

### Security

- The dependency check now lists the Laravel Pint advisory GHSA-x3fj-vxgr-g763 as reviewed. Pint is a code formatter used
  only by developers: it is not installed on DMS servers (they install without development packages) and DMS has no
  `pint.json`. The fixed Pint needs PHP 8.3, and DMS still supports PHP 8.2.

## [0.12.0] - 2026-12-11

### Added

- **22 more free apps in the App catalog** (Software packages, App catalog), with two new categories, Science and education and
  Engineering and CAD: PDFsam Basic, Zotero, GIMP, Krita, Blender 4.5 LTS, Paint.NET, HandBrake, Shotcut, draw.io,
  WinMerge, Greenshot, ShareX, Everything, PowerToys, Java 21 JDK (Eclipse Temurin), R, RStudio Desktop,
  GNU Octave, QGIS (long-term release), FreeCAD, KiCad and LibreCAD. All are free to use without a paid licence. Each one was
  installed and uninstalled through DMS on a Windows 11 PC before it was added. Zotero, HandBrake and LibreCAD stayed on the PC
  after winget reported them uninstalled, so DMS removes them with their own silent uninstaller. Tested and left out: Arduino IDE
  (its installer fails when it installs for the whole PC), DBeaver and Scribus (they could not be uninstalled reliably).

### Fixed

- **A job with an empty payload stopped every job of the PC.** A job made on the Jobs page with the payload {} (for example
  Reconcile software inventory) reached the agent in a form it could not read, so the PC took no other job while it was waiting
  (on a test PC still after more than 10 minutes). Such a job is now sent in a form every agent version reads.
- **App catalog search stayed empty on Ubuntu (Docker) servers.** The daily update of the winget search index runs as root in
  the scheduler container, and the files it wrote could not be read by the web server, so the search said the catalog was not
  downloaded yet and Update now failed with "Permission denied". The update now gives its files to the web server's user.

## [0.11.1] - 2026-12-11

### Fixed

- **Removing a USB / device control policy left USB storage blocked.** A device control policy made on the Policies page had no
  removal. Removing it now undoes exactly what it set: each storage class it named is allowed again, deny-all is cleared and
  each device installation list it set is emptied. What another policy of the PC still sets is kept; the rest is undone (before,
  the whole removal was skipped).
- **Removing a Windows Update policy forced "updates from Microsoft" and left its own settings.** It deleted a WSUS server set
  elsewhere and kept the policy's automatic update option and deferrals. It now deletes exactly the Windows Update policy values
  the policy wrote and sets active hours back to the Windows default (8 to 17). Active hours a person chose on the PC before the
  policy are not remembered. Policies published before this release use the new removal too.
- **Firewall policies added the same rule again on every re-apply, and removing the policy left its rules.** The agent now
  deletes a named rule before adding it, and removing a firewall policy deletes the rules it added. Removal never turns the
  firewall off. Rule names, ports, protocol, profile and program are checked before they reach netsh (no quotes).
- **Publish New Version started with a firewall rule for every policy.** A policy named "Block USB Storage" could be published
  as a firewall rule without noticing. The form now starts with the policy's latest rule, or the catalog preset of the same
  name, or asks to choose a rule type. Device control, App Control and workstation protection rules are in the list, and
  editing such a rule no longer shows it as a firewall rule.
- **The agent build form suggested version 1.0.0.** An agent numbered 1.0.0 contains current features, but printing, imaging
  and Group Policy refused the PC as too old. The form now suggests one above the newest release (at least 1.10.0) and refuses
  lower numbers.

## [0.11.0] - 2026-12-11

### Added

- **Search every winget app in Software packages, App catalog.** A search box over the whole public winget catalog (about
  17,000 apps, from Microsoft's public index): search by name, publisher, id or tag, click Add, and deploy the package to PCs or
  groups as usual. Paid apps that people sign in to after install, such as Microsoft 365 (`Microsoft.Office`) or Adobe Creative
  Cloud, are found and installed the same way; no licence key passes through DMS. The server downloads the index once a day
  (`dms:packages:winget-index`, scheduled), checks it and keeps the previous one when an update fails; "Update now" downloads it
  at once. Turn it off on servers without internet access with `DMS_WINGET_INDEX_ENABLED=false`. The server image now includes
  PHP's zip extension (rebuilt by `dmsctl upgrade`).

## [0.10.6] - 2026-12-11

### Fixed

- **A failed winget install said "No explicit error message was captured" and was retried for nothing.** winget prints its reason
  only in the PC's language and leaves the result's error empty. The server now names winget's exit code on the job page. For
  an installer hash mismatch (`0x8A150011`: the publisher replaced the file behind the same link before the winget catalog was
  updated, as with Google Chrome on 2026-12-11) it explains that retrying soon does not help and how to install at once (add the
  publisher's installer as an MSI or EXE package). Hash mismatches and unknown winget ids (`0x8A150014`) are no longer retried
  automatically; other winget failures are retried as before. DMS never overrides winget's hash check.

## [0.10.5] - 2026-12-11

### Fixed

- **After switching a server from production back to testing mode, pages kept jumping to HTTPS.** Production mode redirected
  plain HTTP with a `301 Moved Permanently`, which browsers store for good, so every page visited in production mode went to
  HTTPS without asking the server again (where nothing answers in testing mode). The redirect is now a `307 Temporary Redirect`:
  browsers do not store it, and it keeps the request method (a POST stays a POST). Takes effect with `dmsctl upgrade`. Browsers
  that already stored the old 301 keep it until their cache is cleared (Chrome/Edge: Ctrl+Shift+Delete, "Cached images and
  files"). Verified on Ubuntu 24.04: production answers 307 for GET and POST, HTTPS works, testing mode serves plain HTTP.

## [0.10.4] - 2026-12-11

### Changed

- **"Delete DMS and ALL its data" (installer menu) and `dmsctl uninstall --purge` now remove everything DMS put on the server.**
  Before, the DMS Docker images (also the `rollback` images `dmsctl upgrade` keeps), the PostgreSQL and Valkey images, the Docker
  build cache and the install log stayed behind and used several GB. The purge now also deletes the images the compose files name
  and DMS's own builds with their rollback tags, untagged image layers nothing uses, the Docker build cache, `/var/log/dms-install.log`
  and copies of the installer that older versions told people to download (`dms-install.sh` in `/root`, the sudo user's home or
  the current folder; only when the file is the DMS installer). An image another container on the server still uses is kept
  and named, never forced. Docker itself stays installed. The menu closes after the purge. "Remove DMS, keep all data" is unchanged.
  Verified on Ubuntu 24.04 (Docker 29): after the purge no DMS container, image, volume or build cache was left, and Docker's
  folders went from 12.7 GB to 36 MB.

## [0.10.3] - 2026-12-10

### Fixed

- **The installer menu's result screens ignored q with `curl ... | sudo bash`** (Status, Diagnostics and every other "Press q to
  go back" screen). They used `less`, which reads keys from the process's own terminal; under sudo's `use_pty` that is sudo's
  pseudo-terminal, which receives no keys. When the menu reads the user's terminal directly (the 0.10.1 fix), the result screens
  now use a built-in viewer that reads keys the same way (arrows, Page Up/Down, Home/End, q). The real-terminal CI job now opens a
  result screen, scrolls, presses q and requires the menu to come back, and proves that `less` (the 0.10.2 behaviour) fails the
  piped case. Verified on Ubuntu 24.04 with sudo 1.9.15.
- **nginx was always reported unhealthy in production mode** (`dmsctl status`, `docker compose ps`), although the dashboard
  worked. The health check fetched `/`, which production mode redirects to HTTPS, and it tested the second `$?` (the result of the
  first test) instead of wget's exit code. It now fetches `/pki/root-ca.pem`, answered on plain HTTP in every mode, and keeps
  wget's exit code. Takes effect with `dmsctl upgrade`.

## [0.10.2] - 2026-12-10

### Fixed

- **Upgrade to 0.10.0/0.10.1 failed and left every page answering 500.** 0.10.0 made dmsctl run artisan as the web user, but the
  mounted `.env` is readable by root only, so Laravel fell back to SQLite ("database.sqlite does not exist") and, after the
  rollback, the app ran without its configuration. Artisan and `dmsctl exec` run as root again; files they create in storage
  (keys, logs) are handed back to the web user (uid 82) after every run, so the keyset 500 from root-owned keys stays fixed.
- Verified on a wiped Ubuntu 24.04 server (2 CPU, 4 GB, Docker 29, PostgreSQL): fresh install with the trust root created, setup
  wizard with MFA, 164 dashboard pages without an error, `dmsctl upgrade`, `dmsctl mode production` (HTTP redirects to HTTPS,
  certificate for the address), and an agent build (1.10.0) on the server. Not yet verified there: a Windows PC enrolling and
  running jobs against it.

## [0.10.1] - 2026-12-10

### Fixed

- **Installer menu ignored every key with `curl ... | sudo bash`** on Ubuntu 24.04 (sudo 1.9.15 with `use_pty`): sudo feeds its
  own pseudo-terminal from its stdin, the pipe from curl, so typed keys never arrived. When sudo's stdin is a pipe, the menu now
  reads keys and draws directly on the user's terminal (settings restored when it closes). A new CI job runs the menu in a real
  pseudo-terminal under sudo 1.9.15 with `use_pty` (piped, not piped, without sudo), presses keys, and proves the 0.10.0
  installer fails the same test.

## [0.10.0] - 2026-12-10

### Added

- **Printing module (pilot).** Deploy printers to Windows PCs from DMS, with print servers your organization already runs:
  CUPS, Samba with CUPS, a Windows print server, and an optional read-only PaperCut connector. Needs **agent 1.10.0**
  (older PCs are shown as refused and picked up after they upgrade). Printers can be `ipp`/`ipps` (default), `smb`
  (`\\server\queue`) or direct `tcpip`; assign them to groups or single PCs. Each PC gets one `print_sync` job with the
  complete list it should have (desired state); DMS removes only printers it added; `dms:printing:tick` reconciles every
  5 minutes. Queues can be imported, created and removed on the print server over pinned SSH (password-confirmed,
  audited). New inventory section `printers`. New permissions `printing.view`, `printing.manage`, `printing.deploy`.
  Docs: `docs/strategy/PRINTING.md`, runbook "Printing", Docs page guide "Printing". **Status: pilot.** Tested with
  automated tests and fakes only: a real Samba print server and a live PaperCut server are **not yet tested** end to end.
  PaperCut files are never shipped; the customer uploads their own client MSI as a package.
- **Server mode: testing or production.** The Ubuntu server menu (`sudo dms-setup` > Configure Integrations > Server mode)
  and `dmsctl mode testing|production` switch the server between **testing mode** (plain HTTP only, for a test server)
  and **production mode** (HTTPS only: HTTP is redirected, sign-in cookies are secure, links use https). Production mode
  refuses to switch unless the server certificate exists, has not expired and names the address. A switch that leaves the
  dashboard unreachable is undone automatically. Stored as `DMS_SERVER_MODE` in the server `.env`; the application
  applies it over the address and secure-cookie values saved in Settings, and Security hardening shows it. A new server
  starts in testing mode; existing installations keep their behaviour until a mode is chosen. `dmsctl enable-tls` now
  means `dmsctl mode production`. Tested with a shell test that drives the menu and dmsctl against stubbed Docker (60
  checks) and backend tests; **not yet run on a real Ubuntu server with Docker**.

### Security

- **Point and Print can no longer be weakened.** DMS refuses any policy, Group Policy entry, catalog entry or older stored
  rule that would let standard users install printer drivers or switch off print encryption
  (`NoWarningNoElevationOnInstall`, `UpdatePromptSettings`, `RestrictDriverInstallationToAdministrators` = 0,
  `RpcUseNamedPipeProtocol`, `RpcAuthnLevelPrivacyEnabled` = 0), in the dashboard and in the admin API (which had no such
  check). A refused older rule skips only that policy and no longer blocks a PC's other policies.
- The Group Policy catalog no longer offers "Only administrators install printer drivers: No". A GPO that already stores
  that value cannot be saved until the setting is changed.

### Fixed

- **Agent trust root is created on install.** On a fresh Ubuntu/Docker server every job on the only PC failed with `E_SIG_UNKNOWN_KID`:
  nothing ever ran `dms:trust-root init`, so `/api/v1/device/keyset` carried no `root_signature` and a freshly enrolled agent (no pinned root,
  not enrolled before) rejected it as `not_provisioned`. New idempotent `php artisan dms:trust-root ensure` (creates the root only when none
  exists and no device is enrolled, offer window closed, never rotates, audited as `trust.root.init.auto`; `--require` fails when devices exist
  and there is still no root) runs from `dmsctl install`, `upgrade` and `restore`, `docker-deploy.sh`, `deploy.sh`, `deploy/windows/install.ps1`
  and the setup wizard finish. A failure is a loud warning and never rolls back an install or upgrade. A server with enrolled PCs and no root is
  warned about, not changed. The agent is unchanged: it still never accepts an unsigned keyset outside its migration window.
- **Dashboard: no root, no installer.** Settings > Certificates & trust has an *Agent trust root* card and a password-confirmed, audited
  *Create the agent trust root* action (platform.admin; refuses when a root exists). Agent delivery and Enroll Devices warn in red and refuse to
  build an installer (and the signed install-script link answers 409) while there is no root. New Security hardening control and a setup summary line.
  Job details and the device page explain `E_SIG_UNKNOWN_KID` and `not_provisioned`/`rejected` in plain words (English and Turkish).
  PCs installed before the root existed must be reinstalled with a new installer (docs: SETUP_AND_PKI, UBUNTU_GO_LIVE, deploy/README).
- **Keyset 500 after a root created as root.** `dmsctl exec`/artisan ran as root inside the container, so a key file it created
  (`storage/app/keys/root-*.sk`, mode 0600) could not be read by php-fpm and `/api/v1/device/keyset` answered 500. dmsctl now runs artisan
  and `exec` as the web user (`DMS_EXEC_AS_ROOT=1` to opt out), `upgrade` gives storage back to the web user first, an unreadable key is
  logged with the fix, and the keyset answers 503 `trust_root_unusable` (never an unsigned keyset). Recovery on an older server:
  `sudo chown -R 82:82 /opt/dms/shared/storage`.
- **Device page 500 on PostgreSQL.** `PrintingOverview::forDevice` compared uuid columns with the placeholder `'-'` for a PC in no group (SQLSTATE
  22P02; SQLite accepts it, so tests passed). Fixed; a non-uuid `package_version_id` in a job payload is skipped; device routes now require a uuid.
  New tests inspect the query bindings so the SQLite suite catches this class of bug.
- Round 6 fixes: every validation message now shows (not only the first), enrollment token and sealed profile dates use the page language format, the Access users counter line is translated in Turkish, and the autonomy list no longer prints "Global global".
- Dashboard texts: the autonomous simulation form and preview use plain labels, runbooks on the Docs page are shown as formatted text,
  assistant citations and integration card names are shown in the page language without repeating the connector name.
- A PC enrolled with a USB kit or a sealed-image token into a group never received that group's policies and packages.
  It now does (and also receives that group's printers).
- After DMS was moved to another drive or folder (restore, new server), it could no longer read its signing keys because
  their old absolute paths were stored: the keyset was not signed and agents stopped running jobs. DMS now also looks for
  the same key file in its key folder (never outside it).
- Every page was tested in the browser like a person would (English and Turkish, five copies of DMS with demo data); 111
  findings were fixed. The most important: changing your own password now asks for the current password and new local
  passwords need at least 12 characters; Turkish mode no longer rewrites names and notes typed by admins ("QA Group",
  an asset note "Cancel"); validation messages use readable field names in both languages; forms keep what you typed
  after an error; destructive buttons (rooms, profiles, licences, articles, workflows, admin-rights grants) ask first;
  the "Required services are not running" notice no longer blocks every page; inputs and dialogs are readable in the
  dark theme; PCs with an agent that is too old for printing are shown as refused everywhere; many English texts left
  on Turkish pages are translated.
- The database grew by about 300 KB per PC for every check-in, without limit: each health snapshot stored a full copy of
  the PC's inventory and telemetry, and no history was ever deleted (a lab server reached 3.6 GB with two PCs). Only the
  newest snapshot of a PC now keeps the raw telemetry, and the new daily command `dms:intelligence:prune` deletes health
  snapshots, health and risk scores and feature snapshots older than `DMS_INTELLIGENCE_HISTORY_DAYS` (default 30). The
  newest row of each PC is always kept. On an existing server, run the command once and reclaim the space (SQLite
  `VACUUM`, MySQL `OPTIMIZE TABLE device_health_snapshots`). Incident timelines also got an unchanged new version on
  every check-in; a new version is now written only when the incident summary or narrative changes.
- Round 5 dashboard fixes: the print server list explains a connection error as a translated sentence with the address in code;
  a new integration keeps its English default name when you do not change it; text areas show their placeholder in Turkish;
  the DMS agent is called "ajan" everywhere in Turkish; a second PaperCut connection message uses "organization".

## [0.9.10] - 2026-12-09

### Changed

- Docs, Getting started: a new step "Prepare the server before you enroll PCs" between installing the server and enrolling
  a PC. It lists HTTPS, the addresses in the server certificate (with the `dms:pki` commands), building and activating the
  agent on Agent delivery (`/admin/agent`), the connectivity test and the network path. The same list is in
  `deploy/UBUNTU_GO_LIVE.md` (A7), `docs/FUNCTIONS_GUIDE.md` and the Enroll Devices page help.

## [0.9.9] - 2026-12-09

### Fixed

- **Agent install commands failed on servers that use HTTPS with the DMS certificate** ("Could not establish trust
  relationship for the SSL/TLS secure channel"). A new PC does not trust the DMS internal certificate authority, so
  PowerShell refused to download the installer. The copy command, the Command Prompt launcher, the `.ps1` script and config
  file pushes now carry the DMS root (public part only) and accept a server certificate only when it chains to that root and
  is issued for the address in the command; nothing is added to the PC's certificate store and other HTTPS sites are not
  affected. Tested with real TLS handshakes on Windows PowerShell 5.1 (correct root accepted; another root, a wrong name and
  an address missing from the certificate refused), and with the copy command and launcher downloading over HTTPS. Not yet
  tested against a Linux server enrolment end to end.

### Added

- Agent Delivery and Enroll Devices show a red warning when the address in the command (for example
  `https://<server IP>`) is not in the server certificate, with the addresses it covers and how to fix it (Settings >
  Certificates and trust, issue the server certificate with the address, `dmsctl reload-proxy`, generate again). The agent
  refuses such a certificate, so PCs would install and never connect.

## [0.9.8] - 2026-12-09

### Fixed

- **Agent Delivery, Build and Register failed on Linux servers with "error CS1002: ; expected"** in
  `VhdxSessionManager.cs` line 287. The Docker image builds the agent with the .NET 8 SDK, whose C# compiler reads
  `x is A or B ? [ ... ] : []` differently from the newer compiler the Windows build and the test servers use; brackets around
  the condition make both read it the same. Reproduced and tested with the .NET 8 SDK and `build-agent.sh` on a Windows PC
  (same error before, a complete agent bundle after).

### Added

- A GitHub check that builds the agent on Linux with the .NET 8 SDK and `build-agent.sh`, exactly as Build and Register does
  in the Docker container, and checks the bundle (agent, updater, .NET runtime, installer scripts). Code that only the
  newer compiler accepts can no longer reach a release.

## [0.9.7] - 2026-12-09

### Fixed

- **Agent Delivery, Build and Register failed on new servers.** On Windows, PowerShell could not start ("Loading managed
  Windows PowerShell failed with error 8009001d"): the build got no `SystemRoot`. It now gets the Windows variables it needs
  and none of the dashboard's own settings (APP_KEY, database password). On Linux, .NET refused the default build
  (NETSDK1151): the form asked for a framework-dependent agent, which cannot include the self-contained updater and would not
  run on PCs without .NET anyway. The agent is now always built self-contained; the checkbox and the console option
  `--framework-dependent` are gone. Tested by clicking Build and Register on a Windows server copy, and with the Linux build
  script (run under Git Bash, not yet on a Linux server).
- An unticked "Activate after build" was ignored and the new build became the active release.
- Clicking Make Active on the release that was already active left no active release (new PCs could not be enrolled).
- After a build that takes minutes, the result message and build log were missing: the page's background status checks used
  them up. Polling now stops once a form is sent.
- The build scripts delete their publish and bundle folders after each build (several hundred MB each; ten builds were
  kept and could fill the server disk).

## [0.9.6] - 2026-12-09

### Added

- **App catalog** (Software Packages, App catalog): common free apps (Chrome, Firefox, Thunderbird, Zoom, LibreOffice,
  Acrobat Reader, Notepad++, VLC, Audacity, Inkscape, OBS, 7-Zip, KeePassXC, PuTTY, WinSCP, PowerShell 7, VS Code, Git,
  Python, Node.js, Java, .NET and Visual C++ runtimes) become a ready winget package with one click: install for the whole
  PC, a detection file where one is known, uninstall through winget. Any other winget id can be added too. Organisations can
  add entries in `config/app_catalog_local.php`.
- **Import from URL**: paste an installer's download link; DMS downloads it onto its own server (redirects checked, no
  private addresses, size limit), recognises MSI, Inno Setup, NSIS, WiX Burn and Squirrel installers and suggests the silent
  switches. After you confirm, PCs download the file from DMS, so no vendor site has to be allowed and it works without
  internet on the PCs.

- **Remove a PC from DMS and the domain** (device page, Danger Zone; new permission `devices.decommission`). After a review
  (reason, the PC name typed out, your password) DMS takes the PC out step by step, each step only after the PC confirmed
  the one before: DMS Native Protection and the engine, temporary admin rights, the apps DMS installed (the PC leaves its
  groups first), DMS policy settings, application control, the Windows Update policy and the sign-in package, a final local
  administrator password (kept viewable), leaving the domain for the workgroup `WORKGROUP`, the agent itself, and on the
  server the AD computer account (Samba), the device certificate and the status `decommissioned`. A failed step stops the
  run and can be retried, skipped or cancelled. User files, profiles and other apps are never touched.
- Agent: new job `domain_leave` (leaves the domain without domain credentials; refuses on a frozen PC or a domain
  controller).

### Fixed

- **Every page and button tested through the browser** (five testers in a sandbox copy with demo data, about 580 routes).
  Fixed from what they found:
  - A duplicate package or policy slug showed the database error (500 in production); now a clear message, also in the API.
  - Turkish: a text is translated whole or not at all (no more half-English sentences or translated words inside names),
    titles and "label: value" texts are translated part by part, validation messages are Turkish, and about 1,100 texts of
    pages with data (ticket, protection, imaging, policy versions, integrations) got their translation.
  - Typing mistakes no longer erase data: wrong "name = value" lines (directory person) and wrong script hashes (Settings,
    Ops) are refused and named instead of being dropped silently.
  - Helpdesk tickets can be assigned again (no technician was ever offered).
  - Integrations are switched on only after a test that succeeds (a broken SSO provider showed a sign-in button).
  - Jobs page: the payload is checked per job type, removing or updating the agent asks for the password like the device
    page, the status filter covers all pages, and a hint says when the kill switch holds jobs back.
  - Approvals page: requests with their own decision flow link to it instead of offering buttons that always fail; short
    messages instead of raw JSON.
  - Online/offline is the same on every page; removing a switch returns to the list; a cancelled maintenance command marks
    its run cancelled; an unticked PC of a group room stays removed; a repeating class cannot end before it starts.
  - Refused instead of saved: invalid time zones (profile, setup, blackouts), ftp:// relay addresses, a localhost artifact
    URL, a risk mapping with maximum below minimum, a nameless asset, a warranty that ends before the purchase, a policy
    category that is not "area/topic".
  - The agent connectivity test accepts this server's own LAN address; Group Policy without Samba AD explains what to set
    up; Import from URL and package icons report network errors in plain words (no stack trace per package in the log).
  - Smaller: the "Required services are not running" notice stays closed once dismissed, messages are no longer shown twice,
    the audit log has filters and shows names, the captcha hint is right, a signed-in admin opening the login page goes to
    the dashboard, autonomous decisions report a failed execution, and more confirmations and clearer texts.
- **Built-in policies with a scheduled task never reached the PCs**: every policy whose scheduled-task command contains a quote
  (Daily Shutdown, Weekly Reboot, Daily Temp Cleanup, the lab clean-up and daily reboot presets, and approved policies of your
  own) and the Fast Reboot Restore preset were cancelled silently at delivery (audit `policy.privileged.dispatch_blocked`,
  `payload_not_in_version`): DMS escapes the quotes, or builds the restore script, when it sends the policy, and the delivery check
  compared that text with the stored one. The check now accepts DMS's own form of the version. Found by applying all built-in
  presets to a Windows lab PC.
- Removing several policies one after another queued a new apply job for every remaining policy each time (28 removals: about 800
  jobs). A policy that already has a job the PC has not received yet is not queued again, and the waiting apply jobs of a removed
  policy are cancelled, so they cannot put it back after its removal.
- Removing a policy with a `command` rule ran its command again (DMS used the command as its own removal), so removing
  "Kiosk: Enforce AppLocker Service" set the service back to automatic. Only the removal the policy defines runs now.
- Removing "Fast Reboot Restore Mode" or "Block USB storage" / "Read-only USB storage" (device control) sent nothing to the PC: it
  kept cleaning folders at every start, or kept USB storage blocked. Their removal rules are sent now, unless another policy of the
  PC still sets the same kind of setting.
- Removing the assignment of an App Control policy (Policies page or Application control) left App Control auditing or
  enforcing on the PC. DMS now sends `app_control_remove` (no approval needed, the safe direction) when no other policy of the PC
  has an App Control rule.
- "Kiosk: Enforce AppLocker Service": its removal (`sc.exe config AppIDSvc start= demand`) is refused by Windows 11 ("Access is
  denied"); it now writes the service's start type (manual) in the registry, which DMS never deletes. Policies created from the
  preset before keep their old removal; re-create them from the preset to get the new one.
- Agent: a local group rule that removed members reported the PC as non-compliant even though the removal worked (it judged the
  members read before the removal); it now reads the group again and names the removed members.
- The detection check entered on the package version form never reached the PCs (it was saved as `{type, value}`, which
  the payload dropped), so installs were judged by the exit code alone. It is now saved in the shape the agent checks, a
  value that does not fit is refused, and versions saved before are converted when they are sent.
- **Uninstalls are checked**: after the uninstaller reports success, the PC confirms with the package's detection that the app is
  really gone (it waits up to two minutes for uninstallers that finish in the background), otherwise the job fails. On a lab PC
  winget reported Firefox and Thunderbird as uninstalled while they stayed; the catalog now uses Mozilla's own silent uninstall for
  them, and Python's cached installer (which winget cannot find when it ran as SYSTEM) for Python.
- Catalog apps tested on a Windows 11 lab PC: all 24 installed through DMS. PowerShell now installs as MSI (winget picked the
  MSIX), and Audacity 4 no longer has a wrong detection path.
- winget uninstall no longer narrows the match with `--source`/`--scope` (it missed an installed app and reported it as gone).
- winget from App Installer failed to start as SYSTEM on PCs without the Visual C++ Redistributable (0xC0000135); the agent now
  starts it with its runtime folders.
- winget installs failed on real PCs: the agent runs as SYSTEM, whose PATH has no winget. The agent now finds winget in the
  App Installer folder, installs machine-wide when the package says so, can pin a version, and checks the package id
  before it reaches the command line.
- `uninstall_agent` now deletes the `DMSAgent-Watchdog` scheduled task, which was left behind and pointed at removed files.
  It can also remove the device certificate and restart the PC (used by the removal above).

### Changed

- The Workstation Protection review page lists the PCs an action would skip (for example "Uninstall engine" on a PC
  without the engine, or "Uninstall DMS Native Protection" on a PC without it), with the reason, before you confirm. The
  confirm button counts only the other PCs. When every selected PC would be skipped, the page asks for no password and
  offers only "Back to the computers". The result after confirming says "Nothing was sent: the selected devices were
  skipped" instead of "Nothing new was created". Older review texts are now in Turkish too.

### Known issues

Found in the browser test and not fixed yet (no data loss or security impact): low-contrast labels in the dark theme; the
non-Windows tabs on Enroll devices show the Windows instructions; the package-version, policy-preset and patch-ring forms
lose what was typed after an error; raw JSON boxes on the Autonomy and Assistant pages; a device's audit trail stays empty
after a reboot job; the policy check ignores the provider choice; a stuck imaging upload cannot be deleted; helpdesk timeline
lines that contain a name stay English in Turkish.

## [0.9.5] - 2026-12-07

### Changed

- **Dangerous actions are confirmed with your own password; no second person is needed.** Engine uninstall, Native
  Protection install and uninstall, discarding maintenance changes, emergency recovery codes, commands that run as
  SYSTEM, privileged policies, agent policies that allow commands, application control enforce, revealing local
  administrator passwords, temporary administrator rights, role rules that give administrator rights, patch runs that
  restart protected PCs, automation runs, remote sessions and helpdesk changes now ask the acting admin for their
  password and run at once. The approval is still recorded in their name, and every confirmation and refused password is
  in the audit log. Actions proposed by the AI assistant or an automation still wait until an admin confirms them with
  their password. The settings `protection.approvals.require_distinct_approver` and
  `DMS_POLICY_PRIVILEGED_REQUIRE_SECOND_PERSON` are gone.
- The generic approvals page refuses protection approvals; they are decided only in the protection area.

### Removed

- The "Start Agent Backend" button and the `/admin/agent/backend/start` page. The server runs the agent backend as a
  service and restarts it by itself; the pages point to `sudo dmsctl logs agent-backend` when it is down.

### Fixed

- **Uploaded logos did not show** when the dashboard was opened through another address than the one it was installed
  with: branding images are now stored and shown as site paths (`/uploads/branding/...`). Email keeps full links.
- The device page described the agent uninstall wrongly; the text now says what is removed.
- .NET build caches (`agent/.nuget/`, `.dotnet/`) are no longer tracked by git.

## [0.9.4] - 2026-12-07

### Fixed

- **"Agent backend server is not running" on every page of a Docker installation**, although the service was running.
  The page read the service address with `env()`, which returns only the default (`127.0.0.1`) once the configuration
  is cached, as on every production server; the Docker service is `agent-backend`. The agent backend settings, the agent
  build folder, self sign-up, the command signature modes and the top bar cache time are now read through config. A
  test fails whenever application code calls `env()` again. Docker restarts the agent backend by itself
  (`restart: unless-stopped`); nothing needs to be clicked.
- `dmsctl start` and `restart` (and the menu's service actions) rebuild the configuration cache, so edits to `.env` take
  effect. The guides explain why the cache must not be cleared on a Docker installation (`.env` is readable by root only)
  and how to rebuild it.
- A protection-engine test raced the end of a released operation on slow machines and stopped the first 0.9.4 build;
  it now waits for the engine to accept work again.
## [0.9.3] - 2026-12-07

### Fixed

- **Signing in with MFA failed with "Something went wrong" (error 500)** once a code had been used before, which is always
  the case for the first administrator after the setup wizard. The replay check that refuses a code used twice referred
  to a variable it did not receive. A new end-to-end test follows the first installation without mocks: the wizard with
  a real authenticator code and an internal CA, sign-out, password, a real MFA code, the dashboard, and the same code
  refused a second time.
- **Upgrading from 0.9.0 showed "Upgrading to ... failed"** although the upgrade worked: the installer ran the old `dmsctl`,
  which ended every command with exit code 1. The installer now moves the code to the new release itself and lets that
  release's `dmsctl` do the upgrade; if the upgrade fails, the code goes back to the previous version.
## [0.9.2] - 2026-12-07

### Security

- The Profile page drew the MFA QR code with an online service (api.qrserver.com), sending the account's MFA secret to a
  third party. QR codes are now drawn on the DMS server (bacon/bacon-qr-code, BSD-2-Clause).
- The Profile page showed the MFA secret (key, link, QR code) also after MFA was switched on; it is now shown only while
  MFA is being set up.

### Added

- The setup wizard shows a QR code for the first administrator's authenticator app; the key and the link stay as a fallback.

## [0.9.1] - 2026-12-07

Fixes the first installation on a real Ubuntu server.

### Fixed

- `dmsctl` ended every command with exit code 1, also after a successful run (its clean-up on exit ended with a false
  test). The installer therefore reported "Building the containers and starting them failed" right after a successful
  installation, and the GitHub deploy workflow would have reported failures the same way. The installer's own exit
  handler keeps the exit code too.
- The installer menu keeps **Install DMS Server** available on a server where DMS is installed: running it again finishes
  or updates the installation (newest stable release, database dump first; the address and secrets stay).

### Changed

- Dependencies: vite 8.4, laravel/tinker 3.2, NuGet minor and patch updates, newer GitHub Actions versions. `composer.json`
  pins the PHP platform to 8.2, and Dependabot ignores major versions that belong to planned platform upgrades.
- README rewritten for organisations: install in about 15 minutes, everything DMS does, and what each integration (OpenLDAP,
  Samba AD, Active Directory, Keycloak and other OpenID Connect providers, MeshCentral, Guacamole, RustDesk, NetBox, LibreNMS,
  Zabbix, SNMP, Prometheus, SMTP, syslog, webhooks, S3, SFTP, local AI) adds, with a typical school or university setup.

### If you installed 0.9.0

DMS itself was installed and running; only the installer's last steps were skipped. Run the installer again and choose
**Install DMS Server**: it moves to 0.9.1 and finishes (the `dmsctl` and `dms-setup` commands, firewall, setup token).
## [0.9.0] - 2026-12-07

First versioned release, for a **pilot** (a few lab rooms), not yet for a whole campus. Version 1.0.0 follows when the pilot
has passed and the items under "Not tested yet" below have been tested on real machines.

### Included

- Device management: enrolment, inventory, jobs, packages, policies with priority and drift repair, dynamic groups (OU targeting).
- Windows sign-in with existing OpenLDAP accounts (no password change), sealed delivery of directory passwords, leaver lifecycle.
- Samba AD Group Policy managed from DMS: GPOs, security filtering, WMI filters, ADMX templates, import and export.
- Workstation protection (DMS Freeze; Native Protection is experimental), imaging, backups, internal PKI, setup wizard.
- Dashboard in English and Turkish.
- Ubuntu install and operations through `deploy/scripts/install.sh` and `dmsctl` (Docker), guide in `deploy/UBUNTU_GO_LIVE.md`.
  The installer is a full-screen menu (install, upgrade, integrations, services, backup and restore, diagnostics, repair,
  uninstall) with a progress screen; `sudo dms-setup` opens it again later. New `dmsctl` commands: `version`, `start`,
  `stop`, `restart`, `logs`, `doctor`, `uninstall` (keeps all data unless `--purge --confirm <host name>`), `menu`.

### Changed

- Libraries updated to fixed versions (Symfony, Guzzle, Laravel, CommonMark, axios, vite and others); the SSH/SFTP library
  is phpseclib 4. The domain-controller connection was checked against a Samba DC after the change.
- Releases: `VERSION` file, release workflow that publishes a GitHub release only after every test passes, deploy workflow
  that installs only stable releases, `install.sh --ref latest`, `dmsctl version` and `dmsctl upgrade --version`.

### Tested on real systems

A Samba AD domain controller, an OpenLDAP server, a virtual and a physical Windows PC (see Docs > Security and operations >
Tested so far in the dashboard).

### Not tested yet

- The Linux install, backup, restore and upgrade path on a real Ubuntu server.
- Offline sign-in grace, several domain controllers, command-job approval by two people.
- Native Protection and re-imaging on physical PCs; the load of a large site on the Linux server.
