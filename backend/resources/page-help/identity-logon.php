<?php

return [
    'admin.identity.logon.activity' => [
        'purpose' => 'Every Windows sign-in attempt made with the DMS sign-in tile: who, on which computer, the result, why it failed and how long it took. Passwords are never recorded.',
        'actions' => [
            'Choose a time window, or enter an exact From and To, and press Apply.',
            'Filter by result (successful or failed), by user name or by computer name.',
            'Click a computer name to open that computer.',
            'Open the Service tab to see the health of the sign-in service, or the Settings tab to change how sign-in works.',
        ],
        'sees' => [
            'Four numbers for the chosen period: successful sign-ins, failed sign-ins, average time and the time 95 out of 100 sign-ins stay under.',
            'A bar chart of sign-ins per hour (per day for long periods), green-blue for successful and red for failed.',
            'A table with time, user, computer, action, result, reason and time taken.',
        ],
        'know' => [
            'User names are personal data. Records are deleted after the number of days set in Windows sign-in settings (90 by default).',
            'A failed sign-in is usually a wrong password, a locked or disabled account, or a service that could not be reached; the reason column says which.',
            'Computers that are not enrolled in DMS show only the computer name that Windows reported.',
        ],
        'related' => [['Windows sign-in service', 'admin.identity.logon.service'], ['Windows sign-in settings', 'admin.identity.logon.settings'], ['Directory overview', 'admin.directory.index']],
    ],

    'admin.identity.logon.service' => [
        'purpose' => 'The Windows sign-in service is part of DMS and runs on this server. This page shows whether it is on, its version, when it last reported, and whether OpenLDAP and the Samba domain controllers answer. It is also where you send the sign-in tile to computers.',
        'actions' => [
            'Turn the service on or off in the Settings tab.',
            'Create a new token if you suspect the token file was exposed. The running service picks it up by itself and the old token works for 10 more minutes.',
            'Rotate the key, or the token and the key together, with the same grace window. Confirm the key fingerprint after comparing it with the service log.',
            'Revoke delivery to stop sending settings to the service at once, then turn the service on again to enrol it with a new token and key.',
            'Upload the Windows package (.zip or .msi) and give its version. DMS computes its fingerprint itself.',
            'Send to computers: Configure sends the settings, Install installs the package, Report status asks the computer for its health now, Remove uninstalls the tile. Choose the computers and press Queue.',
        ],
        'sees' => [
            'Service state, version, last report time and token age.',
            'OpenLDAP servers and Samba domain controllers with reachable or failed and the answer time.',
            'The active package with its version, size and SHA-256 fingerprint.',
        ],
        'know' => [
            'The service only talks to DMS over this server\'s own loopback address, with a local token that is kept in a protected file and never shown.',
            'The directory account passwords live in Integrations (encrypted) and are handed to the service sealed: encrypted to a key only the service holds. Plain HTTP on the local channel is acceptable only because of that.',
            'While Allow legacy unsealed delivery is on, a service without a key still gets the passwords unsealed and this page shows a warning. Switch it off once the service is updated.',
            'Test the tile on a lab computer or a virtual machine first. The normal Windows password sign-in always stays available.',
            'Computers receive jobs the next time they check in. The address you enter must be one the computers can reach, not localhost.',
        ],
        'related' => [['Authentication activity', 'admin.identity.logon.activity'], ['Windows sign-in settings', 'admin.identity.logon.settings'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.identity.logon.settings' => [
        'purpose' => 'Choose which directory connections Windows sign-in uses and how it behaves: limits, what happens when the service is unreachable, and the words on the sign-in screen. No passwords are entered on this page.',
        'actions' => [
            'Turn the Windows sign-in service on or off.',
            'Choose the OpenLDAP connection and the Samba AD connection. Create or edit them in Integrations.',
            'Set the user name attribute, the attribute map and whether new accounts are created automatically.',
            'Set the attempt limits, the service timeout and the fallback when the service cannot be reached.',
            'Set the tile label, an optional help line, and how long sign-in records are kept. Press Save settings.',
        ],
        'sees' => [
            'Only selections and policies. Connection details and account passwords stay in Integrations.',
            'A read-only view if you may see but not change these settings.',
        ],
        'know' => [
            'Every change is recorded in the audit log, without any secret.',
            'Native fallback lets people who are already in sync sign in even if the service is down; Deny blocks the tile until it is back.',
            'The Samba AD connection holds the managed unit (OU), the domain controller to write to and the marker attribute.',
        ],
        'related' => [['Authentication activity', 'admin.identity.logon.activity'], ['Windows sign-in service', 'admin.identity.logon.service'], ['Integrations', 'admin.integrations.index']],
    ],
];
