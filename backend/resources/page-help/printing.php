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
            'Tiles: how many printers exist, how many are turned on, how many assignments there are and how many PCs were refused.',
            'PCs by printer sync status: waiting, sent to the PC, done, partly done, failed or refused.',
            'A yellow note when printing is turned off.',
            'The Set up printing checklist with live status per step, and the PaperCut card when PaperCut is connected.',
        ],
        'know' => [
            'Nothing reaches a PC while printing is turned off.',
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
            'One row per printer: name, kind (IPP, shared SMB or direct TCP/IP), address, location, number of assignments and whether it is turned on.',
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
            'Only the fields the chosen kind needs. Wrong characters are refused with a message at the top of the page.',
        ],
        'know' => [
            'A direct TCP/IP printer needs the name of a driver that is already installed on the PC. DMS never installs a driver from a file.',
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
            'How many PCs the printer reaches now.',
            'The groups and PCs it is assigned to.',
        ],
        'know' => [
            'Removing an assignment or deleting the printer removes it from those PCs at their next sync.',
            'A printer that was already on a PC before DMS is never touched.',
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
            'DMS ships no PaperCut files. You need your own PaperCut licence, and you confirm that when you connect PaperCut.',
        ],
        'related' => [['Overview', 'admin.printing.index'], ['Print servers', 'admin.printing.servers']],
    ],
];
