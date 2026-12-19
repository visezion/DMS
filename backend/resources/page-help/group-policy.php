<?php

return [
    'admin.gpo.index' => [
        'purpose' => 'Group Policy objects (GPOs) of the Samba AD domain. A GPO holds settings that Windows applies by itself on domain PCs, at start-up, at sign-in and about every 90 minutes. This page appears only while a Samba AD connection is enabled.',
        'actions' => [
            'Open a GPO to see or change its settings, where it is linked, its status, its history and the PCs that applied it.',
            'Create a GPO: it starts empty and linked nowhere, so it changes nothing until you link it.',
        ],
        'sees' => [
            'In Modern view: the gate track, apps waiting for approval, policy readiness rings, the PC wall (Application control); the GPO shelf, the change journal and the per-PC layer stack (Group Policy); the control list (Security hardening).',
            'Every GPO with its status, version numbers (computer / user), number of links and the PCs that reported it as applied.',
            'Badges for built-in GPOs, GPOs changed outside DMS, and GPOs that set the same registry value as a DMS policy.',
        ],
        'know' => [
            'Changes run samba-tool on the DMS server, so they need a Linux (Docker) DMS server and a Group Policy admin account in the Samba AD connection. Viewing works everywhere.',
            'Use Group Policy for per-user settings (command prompt, Task Manager, drive mappings) and DMS policies for computer settings. Do not set the same value in both.',
        ],
        'related' => [['Organization (OUs)', 'admin.gpo.containers'], ['Group Policy history', 'admin.gpo.history'], ['DMS policies', 'admin.policies'], ['Windows sign-in', 'admin.identity.logon.activity']],
    ],

    'admin.gpo.show' => [
        'purpose' => 'One Group Policy object: its settings, where it is linked, whether its computer and user parts are on, what DMS changed, and which PCs applied it.',
        'actions' => [
            'Settings: choose values from the list, or add a registry setting by key; Save sends only the differences.',
            'Links: link to the domain or an OU, enforce, turn a link off, change the order or unlink.',
            'Status and name: turn the computer or user part off, rename, or delete (DMS keeps a backup first).',
            'Filtering: who the GPO applies to inside the OUs it is linked to (security groups, or Authenticated Users) and its WMI filter.',
            'Export downloads the GPO as a DMS file; Import (on the list) makes a new GPO from such a file or from a Registry.pol of a GPMC backup.',
            'PCs: see which PCs applied the GPO and why others did not.',
        ],
        'sees' => [
            'In Modern view: column browser, connection status pane, settings finder, filter cards and one layout per GPO section.',
            'A warning when a DMS policy sets the same registry value, and when the GPO was changed outside DMS since it was last read.',
        ],
        'know' => [
            'Default Domain Policy and Default Domain Controllers Policy are shown but never changed from DMS.',
            'User settings apply at the next sign-in; computer settings at the next refresh (Refresh now on a PC, or within 90 minutes).',
            'Settings outside the Policies registry keys stay on PCs after the GPO is removed.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Organization (OUs)', 'admin.gpo.containers'], ['Group Policy history', 'admin.gpo.history']],
    ],

    'admin.gpo.containers' => [
        'purpose' => 'Your organization as the domain sees it: the OU tree, the PCs in each OU and the GPOs that apply to them.',
        'actions' => [
            'Pick an OU in the tree (or find it by name) to open it on the right.',
            'Add PCs to the OU: tick them in Add PCs to this OU, or move one PC with Move to.',
            'Link a GPO to the OU, or make a new GPO that is linked straight away; enforce, turn off, reorder or unlink links.',
            'Create an OU inside, several at once from an indented list, rename, move or delete an empty OU.',
            'Block or restore inheritance, and ask the PCs in the OU to refresh Group Policy or send a report.',
        ],
        'sees' => [
            'In Modern view: column browser, connection status pane, settings finder, filter cards and one layout per GPO section.',
            'Each OU with the number of its PCs and linked GPOs.',
            'That apply to PCs here: every GPO a PC in the OU gets, in precedence order, and where each comes from.',
            'Whether each PC is managed by DMS and online.',
        ],
        'know' => [
            'A PC applies GPOs from the domain down to its own OU; the last one wins, and link order 1 wins within a container.',
            'Enforced links also apply below an OU that blocks inheritance.',
            'Computers in no OU get only the domain\'s GPOs. A PC appears once it has joined the domain.',
            'The Domain Controllers OU and the OUs DMS uses are never renamed, moved or deleted.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Group Policy history', 'admin.gpo.history']],
    ],

    'admin.gpo.catalog' => [
        'purpose' => 'The settings the GPO editor offers: the built-in ones, checked against the Windows Administrative Templates, and your organization\'s own.',
        'actions' => [
            'Add a setting: a label, User or Computer, the registry key and value name, the type, and optionally the allowed values or a number range.',
            'Edit or delete your own settings. GPOs that already set a value keep it.',
            'Administrative Templates: import an ADMX file with its ADML file to add its settings to every GPO editor. Remove a template again as a whole.',
        ],
        'sees' => [
            'In Modern view: column browser, connection status pane, settings finder, filter cards and one layout per GPO section.',
            'Your own settings, and every built-in setting with its registry value.',
        ],
        'know' => [
            'Use the value an Administrative Template (ADMX) writes. Keys under Software\\Policies are removed again when a GPO stops applying; others stay on the PC.',
            'A registry value can be in the list only once.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Group Policy history', 'admin.gpo.history']],
    ],

    'admin.gpo.wmi' => [
        'purpose' => 'WMI filters of the domain: queries each PC runs to decide whether a GPO applies to it.',
        'actions' => [
            'WMI filters: queries such as Windows 11 only. Create them here and link one to a GPO on the GPO page (Filtering). The PC skips the GPO when the query finds nothing.',
        ],
        'sees' => [
            'In Modern view: column browser, connection status pane, settings finder, filter cards and one layout per GPO section.',
            'Every WMI filter with its queries and the GPOs that use it.',
        ],
        'know' => [
            'A filter that GPOs still use cannot be deleted. Test a query on a PC first with Get-CimInstance -Query.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Group Policy history', 'admin.gpo.history']],
    ],

    'admin.gpo.setup' => [
        'purpose' => 'How DMS works in the Samba AD domain: where samba-tool runs, the SSH host it uses, and the accounts DMS created for itself. Everything is set up from here; nobody needs to log in to a domain controller.',
        'actions' => [
            'Over SSH: read the host key, compare it, and trust it.',
            'Set up automatically: give the domain\'s built-in Administrator login; DMS creates its Windows sign-in account with only the rights it needs and keeps the Administrator login (encrypted) for Group Policy.',
        ],
        'sees' => [
            'In Modern view: column browser, connection status pane, settings finder, filter cards and one layout per GPO section.',
            'Where samba-tool runs, whether changes are possible, and which DMS accounts are set.', 'After a setup run, each step with its result.',
        ],
        'know' => [
            'Samba writes Group Policy files (SYSVOL) correctly only for the built-in Administrator, so DMS keeps that login, encrypted and never shown, for Group Policy. Every change is audited. Without Group Policy ticked, the password is used once and not kept.',
            'Running the setup again repairs the rights and gives the Windows sign-in account a new password.',
            'Least privilege: the Windows sign-in account may only create users, reset their passwords and write userAccountControl and the marker in the managed OU; the account lifecycle account may only disable, enable and move them. Running the setup removes the full control older versions granted (needs Samba 4.17 or later, otherwise it says what to remove by hand).',
            'The password policy for people who sign in with DMS is a fine-grained policy on their group, so the domain\'s own password rules stay as they are. Restore the domain\'s default password rules if an older DMS version relaxed them.',
        ],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.gpo.history' => [
        'purpose' => 'Every Group Policy change made from DMS: what, by whom, when and whether it worked.',
        'actions' => ['Open a GPO from its row.'],
        'sees' => [
            'In Modern view: the gate track, apps waiting for approval, policy readiness rings, the PC wall (Application control); the GPO shelf, the change journal and the per-PC layer stack (Group Policy); the control list (Security hardening).',
            'Created, renamed, linked, settings changed and other changes, with errors for failed ones.',
        ],
        'know' => ['Changes made in GPMC or with samba-tool directly are not listed here; the GPO shows "Changed outside DMS" instead.', 'Each change is also in the audit log.'],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Audit log', 'admin.audit']],
    ],

    'admin.gpo.device' => [
        'purpose' => 'The latest Group Policy report of one PC: the GPOs it applied, the ones it skipped and why, and errors.',
        'actions' => ['Collect report asks the PC for a new report.', 'Refresh Group Policy now runs gpupdate on the PC, then reports.'],
        'sees' => [
            'In Modern view: the gate track, apps waiting for approval, policy readiness rings, the PC wall (Application control); the GPO shelf, the change journal and the per-PC layer stack (Group Policy); the control list (Security hardening).',
            'Applied and skipped GPOs for the computer and for the signed-in user, the last refresh time and errors.',
        ],
        'know' => ['Reports need agent 1.7.9 or newer and a PC joined to the domain.', 'Refresh applies the computer part at once; the user part at the next sign-in.'],
        'related' => [['All GPOs', 'admin.gpo.index'], ['Devices', 'admin.devices']],
    ],
];
