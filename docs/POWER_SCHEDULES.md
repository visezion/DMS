# Power schedules

Wake PCs before people start work and shut them down when the day is over, on the weekdays you choose, without ever interrupting
someone who is signed in. DMS also shows an honest estimate of the electricity this saves.

Page: **Devices > Power schedules** (`/admin/power-schedules`). Permissions: `power.view` (look) and `power.manage` (create, change,
turn on, delete, run now).

## What a schedule is

| Field | Meaning |
|---|---|
| Name | Free text, unique in the organization. |
| Groups and single PCs | The PCs it covers. A PC that is in two chosen groups, or in a group and picked on its own, counts once. |
| Weekdays | ISO weekdays Monday to Sunday. The buttons **Weekdays** and **Every day** tick the usual sets. |
| Wake time | Local time (HH:MM) to wake the PCs. Optional. |
| Shutdown time | Local time (HH:MM) to shut them down. Optional. At least one of the two is required. |
| Time zone | Defaults to the organization time zone. Times are wall-clock times in this zone and follow daylight saving changes. |
| Don't shut down a PC while someone is signed in | Ticked by default. Unticking it needs a second explicit confirmation: people get the warning and are then signed out by the shutdown. |
| Warning minutes | 0 to 30 (default 10). Shown to people at the PC before it shuts down. |
| Holidays | Dates (year-month-day) on which nothing happens, neither wake-up nor shutdown. |

Creating or changing a schedule, turning it on, and the **Run shutdown now** and **Wake now** buttons ask for your own password and are
audited (`power.schedule.*`, `power.run.*`). Turning a schedule off and deleting it need no password.

## What happens at the scheduled time

The scheduler runs `dms:power:tick` every minute. For every turned-on schedule, an action is **due** when its local time (on a chosen
weekday that is not a holiday) lies in the last 10 minutes. Each action runs **once**: the run is stored with a unique key
(schedule, action, due instant), so a second tick, a restart or two servers never repeat it. An action more than 10 minutes late (for
example the server was down) is skipped, never run hours late. Saving, enabling or editing a schedule re-arms it from that moment, so a
time that has already passed is never caught up.

### Shutdown

For each PC of the schedule:

- **Offline** (not seen for the offline threshold): nothing to do, recorded as "already off".
- **Busy**: left alone, with the reason: a room session is running in its room (Classrooms), a maintenance window or maintenance run is active on it,
  an update run or an image deployment is working on it, or a protection blackout period covers it.
- Otherwise DMS submits the normal `power` command (action `shutdown`, origin `system`, so it uses the same audit and delivery path as every
  other command) with `only_if_no_users` = your sign-in protection choice, `force` = false, `delay_seconds` = 60 when signed-in people are spared
  (the PC checks on arrival, so a long warning would only widen the gap in which someone can sign in), otherwise warning minutes x 60, and a
  plain message such as "This PC shuts down in 10 minutes (scheduled). Save your work."
- The PC itself checks for signed-in users when it receives the command. If someone is signed in, it refuses and the result is recorded as
  "Left on: someone is signed in". The check happens when the command arrives, not at the end of the warning delay.

### Wake

Every PC that is offline, or whose confirmed shutdown came after its last check-in, gets a `wake_on_lan` command. A PC that is already on is recorded as "already on". The magic packet is sent by
another online PC on the same network (see Wake-on-LAN planning). A PC with no such relay is reported as "No PC to relay the wake signal on that
network." A PC that has not yet reported its network inventory is reported as such.

"Done" for a wake-up means the wake signal was sent. DMS cannot see the PC start until it checks in, and Wake-on-LAN must be enabled in the PC's BIOS
and network adapter.

### Outcome per PC

Each run keeps one row per PC: done, waiting for the PC, left on (signed in), left alone (busy), already off, already on, or failed with the
reason. Results arrive when the PC reports; the tick updates the run every minute for 2 days. Counts per run: sent, skipped (signed in), skipped
(busy), offline, already on, failed.

## A PC in more than one schedule

Each schedule acts at its own time on the PCs it covers. DMS does not merge them. The list and the detail page show the PCs that are covered
more than once so you can check that the times do not fight each other (for example one schedule waking a PC at 07:30 and another shutting it down
at 07:45).

## Estimated energy saved

The list page shows **Estimated energy saved (last 30 days): X kWh = Y currency**. It is an estimate, never a measurement.

- For every shutdown that the PC **confirmed**, the PC counts as off from the moment the shutdown was due on the PC (when it reported the
  shutdown scheduled, plus the warning delay) until the earliest of: the next scheduled wake of a schedule that covers the PC, the first
  check-in DMS saw after that moment (more than 3 minutes after, so a cancelled shutdown saves nothing), and 24 hours.
- Hours off x **watts per PC** = kWh. The default is 60 W; set the value that fits your PCs. An optional **price per kWh** and a free-text
  **currency label** turn kWh into a cost. All three are your assumptions.
- A shutdown nobody confirmed (skipped, failed, offline) saves nothing. Time that has not passed yet is not counted.
- Deleting a schedule deletes its history, so its savings leave the 30-day figure.

## Waking PCs without touching them (Wake-on-LAN readiness)

DMS wakes PCs with Wake-on-LAN only. Three things must be true on a PC for that to work: the network card may wake the PC, Fast Startup is
off, and Wake-on-LAN is switched on in the BIOS. The **Wake-up readiness** table on the schedule page and the panel on the device page show
which of the three each PC has. Needs agent 1.15.0; older agents are listed as "Needs agent 1.15.0" and get no job.

| Button | What it does | Password |
|---|---|---|
| Check | Reads the PC and changes nothing (job `power_prepare`, mode `check`). | No |
| Prepare | Allows the wired network card to wake the PC (magic packet only), turns Fast Startup off, and, if you tick the box, switches Wake-on-LAN on in the BIOS. A Group Policy that forces Fast Startup on is respected and reported. | Yes |
| Undo | Puts back what the last Prepare saved. | Yes |

- **BIOS (opt-in).** On Dell, HP and Lenovo business PCs the agent uses the vendor's own WMI interface and changes only Wake-on-LAN and the
  one power-saving switch that blocks it (Dell Deep Sleep, HP S5 Maximum Power Savings). **Every other PC needs Wake-on-LAN switched on in the
  BIOS once, by hand.** The readiness table shows which PCs those are ("Not sure: switch Wake-on-LAN on in the BIOS by hand"); DMS never
  claims such a PC can be woken.
- **BIOS administrator password.** Only if the BIOS has one: save it on the schedule page (**BIOS administrator password**, needs your
  password). It is stored encrypted with the application key and never shown again (only "set" or "not set" and a remove button). It leaves the
  server only sealed to one PC's own key (`dms-bios-v1`: P-256 ECDH + HKDF-SHA256 + AES-256-GCM, info `dms-bios-v1|key id|device id in lower
  case|bios`, the twin of `dms-backup-v1`). Every readiness result carries the PC's public key; a PC DMS has not checked yet gets no password
  until you run **Check**. The password is not in the job record after the result, nor in audit records, logs or pages; the audit record says only
  `bios_password_used: yes/no`.
- **Verified.** Wake-on-LAN is shown as verified only after a real wake: the PC checked in after a scheduled wake-up signal.

### One relay per network

A magic packet has to be sent by a PC that is on in the same network. When a shutdown would turn off **every** DMS PC that is online in a network
(the IPAM subnet when DMS knows it, else the /24), DMS keeps **one** PC of the schedule on: a PC marked **Wake relay for its network** on its device
page first (needs `power.manage`, audited), otherwise the PC seen most recently. Its entry reads "Kept on as wake relay". A network where another
PC stays on anyway needs no relay. Turn **Keep one PC on per network as the wake relay** off in the schedule only if an always-on PC does it. The
schedule page lists the relay per network, or "No relay: wake-up will fail for these PCs.". A relay is kept only when the schedule has at least
one other PC in that network (PCs that are already off count, they need waking too). The schedule's only PC in a network is shut down like any
other: keeping it on would wake nobody and would only cancel its shutdown every day. The schedule page then says in red that nothing is left on
to wake it; add a second PC with the agent there, or mark an always-on PC of that network as wake relay. (Before 2026-12-15 such a PC was kept
on, so its schedule never shut it down; found on TESTPC.)

### Proof of a wake

From the wake time on, a PC that checks in after the signal was sent is recorded as **Woke up** and its readiness gets the verified time. A PC that
has not checked in 30 minutes after the wake time is recorded as **Did not wake up** with the hint "Check the BIOS Wake-on-LAN setting, the
network card setting, or whether a relay PC was on in that network."

### Wake after a shutdown

A PC whose shutdown DMS confirmed (`down_at`) at or after its last check-in is off, even if that check-in is still inside the offline
threshold. Before this fix a wake 7 minutes after a confirmed shutdown was skipped as "The PC is already on". Such PCs are woken (the command carries
`known_off`).

## Relation to other features

- The policy preset *Recurring power schedule* shuts PCs down at a fixed time even when someone is working. Power schedules are the better
  replacement. The preset stays available.
- Classrooms: a PC in a room with a running session is never shut down by a power schedule.
- Maintenance schedules, update runs and blackout periods are respected the same way.
- Requires agent support for `power_action` and `wake_on_lan`, which the agent already has.

## Not proven by tests

Automated tests cover the timing, targeting, safeguards, payloads and Wake-on-LAN planning. Only a real PC proves that a signed-in
session makes the agent refuse, that the shutdown warning is shown, that the PC powers off, and that a magic packet wakes a PC
(BIOS and switch settings matter).
