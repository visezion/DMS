<?php

return [
    'admin.gpo.index' => [
        'purpose' => 'Group Policy objects (GPOs) of the Samba AD domain. A GPO holds settings that Windows applies by itself on domain PCs, at start-up, at sign-in and about every 90 minutes. This page appears only while a Samba AD connection is enabled.',
        'actions' => [
            'Open a GPO to see or change its settings, where it is linked, its status, its history and the PCs that applied it.',
            'Create a GPO: it starts empty and linked nowhere, so it changes nothing until you link it.',
        ],
        'sees' => [
            'Every GPO with its status, version numbers (computer / user), number of links and the PCs that reported it as applied.',
            'Badges for built-in GPOs, GPOs changed outside DMS, and GPOs that set the same registry value as a DMS policy.',
        ],
        'know' => [
            'Changes run samba-tool on the DMS server, so they need a Linux (Docker) DMS server and a Group Policy admin account in the Samba AD connection. Viewing works everywhere.',
            'Use Group Policy for per-user settings (command prompt, Task Manager, drive mappings) and DMS policies for computer settings. Do not set the same value in both.',
        ],
        'related' => [['Where GPOs apply', 'admin.gpo.containers'], ['Group Policy history', 'admin.gpo.history'], ['DMS policies', 'admin.policies'], ['Windows sign-in', 'admin.identity.logon.activity']],
    ],

    'admin.gpo.show' => [
        'purpose' => 'One Group Policy object: its settings, where it is linked, whether its computer and user parts are on, what DMS changed, and which PCs applied it.',
        'actions' => [
            'Settings: choose values from the list, or add a registry setting by key; Save sends only the differences.',
            'Links: link to the domain or an OU, enforce, turn a link off, change the order or unlink.',
            'Status and name: turn the computer or user part off, rename, or delete (DMS keeps a backup first).',
            'PCs: see which PCs applied the GPO and why others did not.',
        ],
        'sees' => [
            'A warning when a DMS policy sets the same registry value, and when the GPO was changed outside DMS since it was last read.',
        ],
        'know' => [
            'Default Domain Policy and Default Domain Controllers Policy are shown but never changed from DMS.',
            'User settings apply at the next sign-in; computer settings at the next refresh (Refresh now on a PC, or within 90 minutes).',
            'Settings outside the Policies registry keys stay on PCs after the GPO is removed.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Where GPOs apply', 'admin.gpo.containers'], ['Group Policy history', 'admin.gpo.history']],
    ],

    'admin.gpo.containers' => [
        'purpose' => 'The domain and its OUs, with the GPOs linked to each one in order, and the OUs that block inheritance.',
        'actions' => [
            'Create an OU (for example one per lab), delete an empty one, or move a computer into an OU so it gets that OU\'s GPOs.',
            'Block or restore inheritance on an OU.',
            'Ask every enrolled PC in an OU to refresh Group Policy or to send a report.',
            'Open a GPO from its link to change the link.',
        ],
        'sees' => ['Each container with its links: order, enforced, turned off.'],
        'know' => [
            'A PC applies GPOs from the domain down to its own OU; the last one wins, and link order 1 wins within a container.',
            'Enforced links also apply below an OU that blocks inheritance.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Group Policy history', 'admin.gpo.history']],
    ],

    'admin.gpo.catalog' => [
        'purpose' => 'The settings the GPO editor offers: the built-in ones, checked against the Windows Administrative Templates, and your organisation\'s own.',
        'actions' => [
            'Add a setting: a label, User or Computer, the registry key and value name, the type, and optionally the allowed values or a number range.',
            'Edit or delete your own settings. GPOs that already set a value keep it.',
        ],
        'sees' => ['Your own settings, and every built-in setting with its registry value.'],
        'know' => [
            'Use the value an Administrative Template (ADMX) writes. Keys under Software\\Policies are removed again when a GPO stops applying; others stay on the PC.',
            'A registry value can be in the list only once.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Group Policy history', 'admin.gpo.history']],
    ],

    'admin.gpo.setup' => [
        'purpose' => 'How DMS works in the Samba AD domain: where samba-tool runs, the SSH host it uses, and the accounts DMS created for itself. Everything is set up from here; nobody needs to log in to a domain controller.',
        'actions' => [
            'Over SSH: read the host key, compare it, and trust it.',
            'Set up automatically: give the domain\'s built-in Administrator login; DMS creates its Windows sign-in account with only the rights it needs and keeps the Administrator login (encrypted) for Group Policy.',
        ],
        'sees' => ['Where samba-tool runs, whether changes are possible, and which DMS accounts are set.', 'After a setup run, each step with its result.'],
        'know' => [
            'Samba writes Group Policy files (SYSVOL) correctly only for the built-in Administrator, so DMS keeps that login, encrypted and never shown, for Group Policy. Every change is audited. Without Group Policy ticked, the password is used once and not kept.',
            'Running the setup again repairs the rights and gives the Windows sign-in account a new password.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.gpo.history' => [
        'purpose' => 'Every Group Policy change made from DMS: what, by whom, when and whether it worked.',
        'actions' => ['Open a GPO from its row.'],
        'sees' => ['Created, renamed, linked, settings changed and other changes, with errors for failed ones.'],
        'know' => ['Changes made in GPMC or with samba-tool directly are not listed here; the GPO shows "Changed outside DMS" instead.', 'Each change is also in the audit log.'],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Audit log', 'admin.audit']],
    ],

    'admin.gpo.device' => [
        'purpose' => 'The latest Group Policy report of one PC: the GPOs it applied, the ones it skipped and why, and errors.',
        'actions' => ['Collect report asks the PC for a new report.', 'Refresh Group Policy now runs gpupdate on the PC, then reports.'],
        'sees' => ['Applied and skipped GPOs for the computer and for the signed-in user, the last refresh time and errors.'],
        'know' => ['Reports need agent 1.7.9 or newer and a PC joined to the domain.', 'Refresh applies the computer part at once; the user part at the next sign-in.'],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Devices', 'admin.devices']],
    ],
];
