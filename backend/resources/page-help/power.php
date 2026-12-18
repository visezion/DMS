<?php

return [
    // ---------------------------------------------------------------- Power schedules
    'admin.power.index' => [
        'purpose' => 'Wake PCs before people start work and shut them down when the day is over, on the weekdays you choose, and see what it saved.',
        'actions' => [
            'Click New power schedule and choose a group or single PCs, the weekdays, a wake time and a shutdown time.',
            'Open a schedule to see what it did on each PC, to turn it on or off, or to test it.',
            'Set the watts per PC, the price per kWh and a currency label to make the energy estimate match your lab.',
            'Save the BIOS administrator password, only if the BIOS of your Dell, HP or Lenovo PCs has one.',
            'Every ring on the dial is a schedule; pick a ring or a schedule in the list to see its times and open or edit it, and use the weekday chips to see other days.',
        ],
        'sees' => [
            'Per schedule: the PCs it covers, the days, the times, the next action and the result of the last wake and shutdown.',
            'Estimated energy saved over the last 30 days, with a note on how it is estimated.',
            'A yellow note when a PC is in more than one schedule.',
        ],
        'know' => [
            'A PC that someone is signed in on is not shut down, unless you untick that box and confirm it.',
            'PCs in a running room session, in a maintenance window, in an update run, in an image deployment or under a blackout period are left alone.',
            'The energy figure is an estimate from the watts you set. It is never measured.',
            'A PC in two schedules is acted on by each schedule at its own time.',
            'Power schedules replace the blunt Recurring power schedule policy preset, which shuts PCs down at a fixed time even when someone is working.',
        ],
        'related' => [['Groups', 'admin.groups'], ['Rooms now', 'admin.classroom.index']],
    ],

    'admin.power.create' => [
        'purpose' => 'Make a power schedule: which PCs, which weekdays, when to wake them and when to shut them down.',
        'actions' => [
            'Choose groups and, if needed, single PCs. Use the Weekdays or Every day buttons for the days.',
            'Set the wake time and the shutdown time. Leave one empty to skip that action.',
            'Add holidays, one date per line, when nothing should happen.',
            'Confirm with your password and click Save.',
        ],
        'sees' => ['The form only. Nothing happens to a PC until a scheduled time arrives or you press a test button.'],
        'know' => [
            'Times are wall-clock times in the chosen time zone and follow daylight saving changes.',
            'The warning minutes apply when PCs with someone signed in are shut down too. With the sign-in protection on, a PC with nobody signed in shuts down one minute after the check.',
            'Unticking the sign-in protection box makes the shutdown sign people out. You must confirm that in a second box.',
        ],
        'related' => [['Power schedules', 'admin.power.index']],
    ],

    'admin.power.edit' => [
        'purpose' => 'Change a power schedule.',
        'actions' => ['Change the PCs, days, times or holidays, confirm with your password and click Save.'],
        'sees' => ['The form with the current choices.'],
        'know' => ['Saving restarts the schedule from now: an action whose time has already passed is not caught up.'],
        'related' => [['Power schedules', 'admin.power.index']],
    ],

    'admin.power.show' => [
        'purpose' => 'One power schedule: its settings, a way to test it, and what each wake and shutdown did on every PC.',
        'actions' => [
            'Click Check to read how ready the PCs are for Wake-on-LAN. Prepare and Undo change the PCs and ask for your password.',
            'Click Run shutdown now or Wake now to test it on the schedule\'s PCs. Both ask for your password.',
            'Turn the schedule on or off, edit it or delete it.',
            'Open a run in the history to see the result for each PC.',
        ],
        'sees' => [
            'In Modern view: relays hang from the server on a line that shows their heartbeat; a schedule page shows a 24 hour dial and a dock with Edit, Test it now, readiness, history and delete.',
            'Per PC: done, waiting for the PC, left on because someone is signed in, left alone because it was busy, already off or on, or failed with the reason.',
            'The PCs that are also in other schedules.',
            'The wake relay of each network and the Wake-on-LAN readiness of each PC: network card, Fast Startup, BIOS and the last verified wake.',
        ],
        'know' => [
            'Done for a wake-up means the wake signal was sent. DMS cannot see the PC start until it checks in.',
            'A PC that cannot be woken because no other PC is on its network is reported with that reason.',
            'Woke up and Did not wake up are proof: a PC that checks in after the wake signal woke up, one that has not checked in after 30 minutes did not.',
            'PCs whose BIOS DMS cannot change (anything other than Dell, HP and Lenovo business PCs) need Wake-on-LAN switched on in the BIOS once by hand.',
            'The warning is shown on the PC for the minutes you set; the sign-in check is made when the PC receives the command.',
        ],
        'related' => [['Power schedules', 'admin.power.index']],
    ],
];
