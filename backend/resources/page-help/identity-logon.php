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
            'In Modern view: a success ring, a drawing line chart, filter pills and a timeline of attempts; switches and steppers; the service dock; the account life track; and rule cards with their approval state.',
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
            'Join a computer to the domain from DMS: choose it (and an OU for a new computer account if you like) and press Join to the domain. It joins at its next check-in and restarts about a minute later.',
        ],
        'sees' => [
            'In Modern view: a success ring, a drawing line chart, filter pills and a timeline of attempts; switches and steppers; the service dock; the account life track; and rule cards with their approval state.',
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
            'A join from DMS needs agent 1.15.11 or newer and a thawed computer. The join data goes encrypted to that computer only, once; no domain password reaches it. After the restart the computer must reach the domain controller as its DNS server.',
        ],
        'related' => [['Authentication activity', 'admin.identity.logon.activity'], ['Windows sign-in settings', 'admin.identity.logon.settings'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.identity.logon.settings' => [
        'purpose' => 'Choose which directory connections Windows sign-in uses and how it behaves: limits, what happens when the service is unreachable, and the words on the sign-in screen. No passwords are entered on this page.',
        'actions' => [
            'Turn the Windows sign-in service on or off.',
            'Choose the OpenLDAP connection and the Samba AD connection. Create or edit them in Integrations.',
            'Set the user name attribute, the attribute map and whether new accounts are created automatically.',
            'Set the attempt limits, the service timeout and what happens when the service cannot be reached: Deny, Offline grace (with its hours) or the insecure Native fallback, which needs a tick to confirm.',
            'Set the tile label, an optional help line, and how long sign-in records are kept. Press Save settings.',
        ],
        'sees' => [
            'In Modern view: a success ring, a drawing line chart, filter pills and a timeline of attempts; switches and steppers; the service dock; the account life track; and rule cards with their approval state.',
            'Only selections and policies. Connection details and account passwords stay in Integrations.',
            'A read-only view if you may see but not change these settings.',
        ],
        'know' => [
            'Every change is recorded in the audit log, without any secret.',
            'Deny is the default: when the service is down the tile says it is unavailable. Offline grace lets only people DMS verified on that computer within the chosen hours sign in; Native is legacy and insecure.',
            'Local accounts (.\name) always sign in through Windows. Cached domain logons of the standard Windows tile are separate: hide that tile with Organization sign-in only and lower the Group Policy CachedLogonsCount if needed.',
            'Send the settings to the computers again (Configure) after changing this.',
            'The Samba AD connection holds the managed unit (OU), the domain controller to write to and the marker attribute.',
        ],
        'related' => [['Authentication activity', 'admin.identity.logon.activity'], ['Windows sign-in service', 'admin.identity.logon.service'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.identity.logon.lifecycle' => [
        'purpose' => 'Keeps the Samba AD accounts in line with OpenLDAP. When a person is disabled, suspended or deleted in OpenLDAP, DMS disables their Windows account, so the standard Windows sign-in, Remote Desktop and file shares stop working too, not only the DMS tile.',
        'actions' => [
            'Preview now: see which accounts would be disabled or enabled again, without changing anything.',
            'Choose "Make the changes" to let DMS disable and enable accounts on every run and right after each directory sync.',
            'Optionally move disabled accounts to a quarantine OU inside the managed OU, disable orphan accounts, or delete accounts long after the person was deleted.',
            'Run now, or run past the safety limit after typing DISABLE.',
        ],
        'sees' => [
            'In Modern view: a success ring, a drawing line chart, filter pills and a timeline of attempts; switches and steppers; the service dock; the account life track; and rule cards with their approval state.',
            'The mode, the last run and the last preview with every account they touch and why.',
            'Every AD account DMS knows, its person, its state and the last error.',
        ],
        'know' => [
            'DMS only touches accounts inside the managed OU. An account someone else disabled is never enabled again.',
            'Nothing changes when the last OpenLDAP sync failed or is too old, and a run that would disable more than the safety limit stops.',
            'Files and Windows profiles are never deleted. Deleting accounts is off unless you set a number of days.',
            'Limits: a computer that is offline can still sign the person in with cached Windows credentials until it reaches a domain controller; Kerberos tickets already issued stay valid until they expire (normally up to 10 hours). Signing the person out of their sessions needs agent 1.9.0 or newer.',
            'Every change is in the audit log.',
            'The same run applies the role rules: it moves enabled accounts to their role OU and keeps the DMS group memberships, with its own safety limit. A rule change that would move many people stops; disabling leavers goes ahead.',
        ],
        'related' => [['Windows sign-in settings', 'admin.identity.logon.settings'], ['Role rules', 'admin.identity.logon.roles'], ['Directory sync', 'admin.directory.index'], ['Authentication activity', 'admin.identity.logon.activity']],
    ],

    'admin.identity.logon.roles' => [
        'purpose' => 'Decides from OpenLDAP data which OU inside the managed OU and which DMS security groups each person\'s Samba AD account gets, so user Group Policy can differ for participants, hosts and staff on the same PC.',
        'actions' => [
            'Add a rule: conditions on directory attributes, the user name or membership of a synced directory group, optional exceptions, a target OU and groups.',
            'Test a person to see what the rules in effect give them.',
            'Confirm a rule that gives administrator rights with your password (saving it does this for you), or approve one that was already waiting.',
            'Preview and run the changes on the Account lifecycle page.',
        ],
        'sees' => [
            'In Modern view: a success ring, a drawing line chart, filter pills and a timeline of attempts; switches and steppers; the service dock; the account life track; and rule cards with their approval state.',
            'Every rule in priority order with what it checks, what it gives and whether it is in effect.',
            'The DMS security groups and how many members DMS added to each.',
        ],
        'know' => [
            'The first matching rule with a target OU decides the OU; the groups of all matching rules are combined. Exceptions skip a rule for that person.',
            'DMS only moves accounts that sit in the managed OU itself, in an OU a rule targets, or where DMS put them. An account someone moved elsewhere stays and is reported.',
            'Groups live in OU=DMS Groups. DMS removes only the members it added; members added by hand stay. Built-in AD groups such as Domain Admins can never be used.',
            'A rule that gives administrator rights needs a named directory group or a list of people, and your password when you save it. Changing who it matches or what it gives needs a new password confirmation; until then DMS takes its memberships away.',
            'A new account created at the first DMS sign-in starts in the managed OU and moves to its role OU at the next lifecycle run (every few minutes and after each directory sync). Until then it gets the Group Policy of the managed OU.',
            'Every change of a rule, every decision and every move or membership change is in the audit log.',
        ],
        'related' => [['Account lifecycle', 'admin.identity.logon.lifecycle'], ['Group Policy', 'admin.gpo.index'], ['Directory sync', 'admin.directory.index']],
    ],
];
