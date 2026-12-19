<?php

return [
    // ---------------------------------------------------------------- Software usage
    'admin.software-usage.index' => [
        'purpose' => 'Shows which licensed programs your PCs really use, so you can stop paying for licenses you do not need.',
        'actions' => [
            'Choose the period: the last 30, 90 or 365 days.',
            'Click Add a licensed program to watch a program you pay for.',
            'Click a program name to see its days, the PCs that use it and the PCs that have it installed but never use it.',
            'Click Export CSV to download this table for a spreadsheet.',
        ],
        'sees' => [
            'Modern view: tags on a shelf (register), a product sheet with history (asset), a license wallet, spec plates (hardware), a seat rail per program and a usage timeline (Software usage).',
            'How many PCs reported usage compared with all enrolled PCs.',
            'Per program: seats owned, PCs where it is installed, PCs that used it, total hours, the most PCs on one day, installed but unused PCs, suggested seats and the possible saving.',
        ],
        'know' => [
            'Only PCs with agent 1.14.0 or newer report usage. Older PCs show no use, so the numbers are lower than the real use until they are updated.',
            'Days are the local dates of the PCs: a PC reports each day by its own clock, so a day is not cut at the midnight of the server. The installed counts are refreshed every 10 minutes.',
            'No user names are collected: only which program ran on which PC on which day, and for how many minutes.',
            'Installed counts come from the software inventory and need the installed software name of the program. Without it they show Unknown.',
            'Suggested seats are a hint, not a promise: they are the busiest day, scaled up when only some PCs report. Nothing is uninstalled automatically.',
        ],
        'related' => [['All programs', 'admin.software-usage.all'], ['Software packages', 'admin.packages']],
    ],

    'admin.software-usage.all' => [
        'purpose' => 'Every program that ran on your PCs, most hours first, so you can find the ones worth watching.',
        'actions' => [
            'Search by file name, product or publisher.',
            'Click Track as a licensed program to add a program with its file name filled in.',
        ],
        'sees' => ['Per program file: product, publisher, how many PCs used it, hours and launches in the period.'],
        'know' => [
            'Programs inside the Windows folder and the DMS agent itself are not listed.',
            'Programs with the same file name are added together, whatever the folder.',
        ],
        'related' => [['Licensed programs', 'admin.software-usage.index']],
    ],

    'admin.software-usage.show' => [
        'purpose' => 'The use of one licensed program: per day, per PC, and where it is installed but not used.',
        'actions' => [
            'Choose the period at the top.',
            'Click Edit to change how the program is recognized, the seats or the cost.',
            'Click a PC to open it. You decide yourself whether to remove a program: DMS does not.',
        ],
        'sees' => [
            'Modern view: tags on a shelf (register), a product sheet with history (asset), a license wallet, spec plates (hardware), a seat rail per program and a usage timeline (Software usage).',
            'PCs and hours per day with simple bars.',
            'The PCs that used the program with hours, launches and the last day used.',
            'The PCs that have it installed but did not use it in the period.',
        ],
        'know' => [
            'A PC that does not report usage (older agent) is never listed as installed but unused.',
            'Unknown means DMS cannot tell: give the installed software name of the program and make sure the PCs have a software inventory.',
        ],
        'related' => [['Licensed programs', 'admin.software-usage.index'], ['All programs', 'admin.software-usage.all']],
    ],

    'admin.software-usage.create' => [
        'purpose' => 'Add a program you pay for, so DMS can count how many PCs use it.',
        'actions' => [
            'Give a name and the program file names (for example stats.exe). Use the All programs tab to see the real names.',
            'Optionally set seats owned and the cost of one seat to see the possible saving.',
        ],
        'sees' => ['The form with short hints under each field.'],
        'know' => [
            'File names are not case sensitive. Several names can be given, separated by commas.',
            'The path text is only needed when other programs have the same file name.',
        ],
        'related' => [['Licensed programs', 'admin.software-usage.index'], ['All programs', 'admin.software-usage.all']],
    ],

    'admin.software-usage.edit' => [
        'purpose' => 'Change how a licensed program is recognized, its seats and its cost, or delete it.',
        'actions' => ['Change the fields and click Save.', 'Click Delete to stop watching the program. The recorded usage is kept.'],
        'sees' => ['The same form as when the program was added.'],
        'know' => ['Changing the file names changes the numbers at once, also for past days: they are worked out when the page opens.'],
        'related' => [['Licensed programs', 'admin.software-usage.index']],
    ],
];
