<?php

return [
    // ---------------------------------------------------------------- Printing
    'admin.printing.index' => [
        'purpose' => 'A summary of the printers DMS puts on your PCs and whether the PCs have received them.',
        'actions' => [
            'Click the Printers tile to open the printer list.',
            'Open a PC from the refused list to see why it cannot get printers.',
            'Use the tabs (Printers, Print servers, Settings) to manage each part.',
            'Follow the Set up printing checklist at the top: each step shows whether it is done and has a button that fixes it.',
            'In the PaperCut card, click Refresh status or check that a username exists in PaperCut.',
        ],
        'sees' => [
            'In Modern view: the Print Room rail switches sections; the lamp shows whether printing is on; the paper path shows the next setup step with its button; each tray opens the PCs behind that status; cards show a dot for on, off or needs attention.',
            'Tiles: how many printers exist, how many are turned on, how many assignments there are and how many PCs were refused.',
            'PCs by printer sync status: waiting, sent to the PC, done, partly done, failed or refused.',
            'A yellow note when printing is turned off.',
            'The Set up printing checklist with live status per step, and the PaperCut card when PaperCut is connected.',
        ],
        'know' => [
            'Nothing reaches a PC while printing is turned off.',
            'With PaperCut Print Deploy the print server and printer steps do not apply and are not counted.',
            'Printers are sent by the DMS agent. A PC needs agent 1.10.0 or newer.',
            'DMS never weakens the Windows Point and Print security settings.',
        ],
        'related' => [['Printers', 'admin.printing.printers.index'], ['Print servers', 'admin.printing.servers'], ['Printing settings', 'admin.printing.settings']],
    ],

    'admin.printing.printers.index' => [
        'purpose' => 'Every printer DMS can put on your PCs, with its kind, address and how many PCs or groups get it.',
        'actions' => [
            'Click Add a printer to create one (needs the "Manage printing" permission).',
            'Click Edit on a row to change it, choose who gets it or delete it.',
        ],
        'sees' => [
            'In Modern view: the Print Room rail switches sections; the lamp shows whether printing is on; the paper path shows the next setup step with its button; each tray opens the PCs behind that status; cards show a dot for on, off or needs attention.',
            'One row per printer: name, kind (IPP, shared SMB or direct TCP/IP), address, location, who gets it (groups, PCs and the print profiles that contain it) and whether it is turned on.',
        ],
        'know' => [
            'The name is also the printer name on the PC, so keep it short and clear.',
            'A turned off printer is removed from PCs at their next sync.',
        ],
        'related' => [['Overview', 'admin.printing.index'], ['Print servers', 'admin.printing.servers']],
    ],

    'admin.printing.printers.create' => [
        'purpose' => 'Add one printer. Pick its kind, fill in where it is, then choose who gets it on the next page.',
        'actions' => [
            'Choose the kind: IPP for a CUPS queue or a network printer, shared for a Samba or Windows print server, direct TCP/IP for a printer with its own address.',
            'Fill in the fields that appear for that kind and click Save.',
        ],
        'sees' => [
            'In Modern view: you see a nameplate or recipe card with the live name and lamp, a capsule to pick the kind or step, glass sheets for the fields, and a floating Save capsule.',
            'Only the fields the chosen kind needs. A problem is shown under its field and in a list at the top of the page.',
        ],
        'know' => [
            'A direct TCP/IP printer needs the name of a driver that is already installed on the PC. DMS never installs a driver from a file.',
            'A printer name is unique even when only capital letters differ. For an IPP printer you can paste an http:// or https:// address: DMS saves it as ipp:// or ipps://.',
            'Nothing is sent to a PC until you assign the printer to a PC or a group.',
        ],
        'related' => [['Printers', 'admin.printing.printers.index'], ['Print servers', 'admin.printing.servers']],
    ],

    'admin.printing.printers.edit' => [
        'purpose' => 'Change one printer, choose which groups and PCs get it, or delete it.',
        'actions' => [
            'Change the fields and click Save. The PCs that have this printer are updated at their next sync.',
            'Add or remove a group or a PC under Who gets this printer (needs the "Assign printers to computers" permission).',
            'Delete the printer at the bottom of the page.',
        ],
        'sees' => [
            'In Modern view: you see a nameplate or recipe card with the live name and lamp, a capsule to pick the kind or step, glass sheets for the fields, and a floating Save capsule.',
            'How many PCs the printer reaches now.',
            'The groups and PCs it is assigned to, and the print profiles that contain it.',
        ],
        'know' => [
            'Removing an assignment or deleting the printer removes it from those PCs at their next sync.',
            'A printer that was already on a PC before DMS is never touched.',
            'Deleting a printer also takes it out of the print profiles that contain it. The confirmation names them, and a profile left with no printers shows a warning.',
        ],
        'related' => [['Printers', 'admin.printing.printers.index']],
    ],

    'admin.printing.servers' => [
        'purpose' => 'The CUPS and Samba print servers your printers come from. DMS connects to servers you run; it installs none.',
        'actions' => [
            'Click Add a CUPS server or Add a Samba or Windows print server to connect one (needs the "Manage settings" permission).',
            'Click Edit on a row to change its address or turn SSH queue management on or off.',
            'Use Import queues to list the queues of a CUPS server and add them as printers in one click; Create queue and Remove queue ask for your password again.',
            'Use Prepare a new print server to make the DMS SSH key, get the setup script for the server and pin its host key.',
        ],
        'sees' => [
            'One row per server: name, kind, address, whether SSH queue management is on, how many printers use it and whether it is turned on.',
            'A server that is turned off says to test it and then turn it on.',
        ],
        'know' => [
            'Secrets such as SSH keys are never shown on this page. Only the public key of a new key pair is shown.',
            'The setup script only shares queues to the subnet you type, with no remote administration. ipps:// needs the PCs to trust the CUPS certificate; plain ipp:// is not encrypted.',
            'Turning a server off never removes printers from PCs. A server that printers use cannot be deleted.',
        ],
        'related' => [['Printers', 'admin.printing.printers.index'], ['Printing settings', 'admin.printing.settings']],
    ],

    'admin.printing.settings' => [
        'purpose' => 'Turn printing on for your organization and choose who manages the printers on PCs.',
        'actions' => [
            'Tick Turn printing on and click Save.',
            'Choose DMS or PaperCut Print Deploy as the printer manager.',
            'Choose the PaperCut client package you uploaded, if you use PaperCut.',
        ],
        'sees' => [
            'The current settings and the PaperCut connection, if there is one.',
        ],
        'know' => [
            'With PaperCut Print Deploy, DMS only installs the PaperCut client settings and never adds or removes a printer.',
            'DMS ships no PaperCut files. You need your own PaperCut license, and you confirm that when you connect PaperCut.',
        ],
        'related' => [['Overview', 'admin.printing.index'], ['Print servers', 'admin.printing.servers']],
    ],

    'admin.printing.papercut-client' => [
        'purpose' => 'Put the PaperCut client of your own PaperCut server on your PCs.',
        'actions' => [
            'Zip the client folder of your PaperCut server and upload it in step 1.',
            'In step 2, change the PaperCut server address only if the PCs must reach PaperCut at another address.',
            'In step 3, tick the groups whose PCs get the client.',
        ],
        'sees' => [
            'Whether a client is uploaded, the server it connects to, and per group how many PCs have it installed, failed or are waiting.',
        ],
        'know' => [
            'DMS ships no PaperCut files: it uses the client files of your own PaperCut server.',
            'The MSI alone does not install. Upload the whole client folder.',
            'To take the client off the PCs of a group, remove the package from the group.',
        ],
        'related' => [['Printing settings', 'admin.printing.settings'], ['Print profiles', 'admin.printing.profiles.index']],
    ],

    'admin.printing.pcs' => [
        'purpose' => 'The PCs behind one number of the printer sync status on the Printing page.',
        'actions' => [
            'Click a status at the top to see the PCs that have it.',
            'Open a PC to see every printer it should get and what it reported.',
            'For a PC refused because of an old agent, click Update the agent.',
        ],
        'sees' => [
            'In Modern view: the Print Room rail switches sections; the lamp shows whether printing is on; the paper path shows the next setup step with its button; each tray opens the PCs behind that status; cards show a dot for on, off or needs attention.',
            'Per PC: when it last answered, why it was refused, and per printer what went wrong.',
        ],
        'know' => [
            'The numbers are the same as on the Printing page.',
            'DMS tries failed PCs again by itself, a little later each time.',
            'Only the first 200 PCs of a status are listed.',
            'Without a status in the address the page opens on the first status that has PCs.',
        ],
        'related' => [['Printing', 'admin.printing.index'], ['Printers', 'admin.printing.printers.index']],
    ],

    'admin.printing.profiles.index' => [
        'purpose' => 'Ready-made printer setups: which printers PCs get, how they print, the default printer and the PaperCut client, given to groups and PCs.',
        'actions' => [
            'Click New print profile and follow the numbered steps.',
            'Open a profile to change it, see what the PCs report, or choose who gets it.',
            'Click Export to save a profile as a file, and Import a print profile to use one from another DMS server.',
        ],
        'sees' => [
            'In Modern view: the Print Room rail switches sections; the lamp shows whether printing is on; the paper path shows the next setup step with its button; each tray opens the PCs behind that status; cards show a dot for on, off or needs attention.',
            'One row per profile: its printers, the groups and PCs it is given to, how many PCs it reaches, its priority and whether it is turned on.',
        ],
        'know' => [
            'A PC gets the printers of all its profiles. For one printer\'s settings, the default printer and PaperCut, a profile given to the PC itself wins, then the higher priority, then the name.',
            'An imported profile starts turned off and given to nobody. The file is checked with the same rules as the forms and every problem is listed.',
            'A profile with no printers shows the warning "This profile has no printers."',
            'PrintTickets lists the uploaded PrintTickets. One that a profile uses cannot be deleted.',
        ],
        'related' => [['Printers', 'admin.printing.printers.index'], ['Overview', 'admin.printing.index']],
    ],

    'admin.printing.profiles.create' => [
        'purpose' => 'Make a print profile: choose printers, how they print and the default printer.',
        'actions' => [
            'Give the profile a name and tick the printers.',
            'For each printer, click a ready-made setting such as Save paper, or choose color, two-sided, paper size and more yourself.',
            'Add a missing printer by pasting its address at the top.',
            'Under Advanced, choose a paper tray, a paper type or a vendor option after reading the options from a PC.',
            'Save, then choose the groups and PCs that get the profile.',
        ],
        'sees' => [
            'In Modern view: you see a nameplate or recipe card with the live name and lamp, a capsule to pick the kind or step, glass sheets for the fields, and a floating Save capsule.',
            'The numbered steps, one card per printer with its settings, and the tools to read options from a PC and upload a PrintTicket.',
        ],
        'know' => [
            '"Leave as it is" keeps what the printer already has. People can still change settings for one print job.',
            'Settings of a shared printer on a print server come from the print server.',
            'Printer settings and the default printer need agent 1.13.0 or newer. Older agents still get the printers.',
        ],
        'related' => [['Print profiles', 'admin.printing.profiles.index'], ['Printers', 'admin.printing.printers.index']],
    ],

    'admin.printing.profiles.show' => [
        'purpose' => 'One print profile: its printers and settings, who gets it and what the PCs report.',
        'actions' => [
            'Change the printers, settings, default printer or PaperCut choice and click Save changes. The PCs get the change at their next check-in.',
            'Under Who gets this profile, give it to a group or a PC, or remove it.',
            'Use Read options to read a printer\'s trays and vendor options from a PC, or upload a PrintTicket.',
            'Export the profile to a file, make a copy or delete it.',
        ],
        'sees' => [
            'In Modern view: you see a nameplate or recipe card with the live name and lamp, a capsule to pick the kind or step, glass sheets for the fields, and a floating Save capsule.',
            'How many PCs the profile reaches, and where another profile wins over it.',
            'Per PC and printer: whether the printer is installed and whether its settings were applied.',
        ],
        'know' => [
            'Giving or deleting a profile that reaches more than 25 PCs asks for your password.',
            'Removing a profile takes away only what no other profile or assignment gives the PCs.',
        ],
        'related' => [['Print profiles', 'admin.printing.profiles.index'], ['Printers', 'admin.printing.printers.index']],
    ],
];
