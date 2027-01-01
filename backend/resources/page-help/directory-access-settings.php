<?php

return [
    'admin.directory.index' => [
        'purpose' => 'Overview of the people, groups and computers of your organization. DMS keeps this directory itself; connecting a directory server or single sign-on is optional.',
        'actions' => [
            'Click any counter card (People, Groups, Computers, Local admin passwords, Temporary admin rights) to open that section.',
            'Use the tabs under the title to move between Overview, People, Groups, Computers, Sources and sign-in, Local admin passwords and Temporary admin rights.',
            'Open "My sign-in security" to add a passkey or hardware key for your own console login.',
            'Open "Sources and sign-in" to see or change connected directory servers and single sign-on.',
        ],
        'sees' => [
            'In Modern view: contacts layout: tiles on the overview, contacts grouped by letter on People, folder cards for groups, machine cards for computers, and grouped settings rows for sources.',
            'People: the number of active people, plus how many are suspended or disabled.',
            'Groups: the number of groups and how many units they sit in.',
            'Computers: the number of directory computers and how many are linked to an enrolled device.',
            'Local admin passwords: accounts whose local administrator password DMS manages.',
            'Temporary admin rights: grants active now and requests waiting for approval.',
            'Connected sources: each directory server or single sign-on with its state. "None" is normal.',
        ],
        'know' => [
            'DMS works fully without any external directory. People can be added by hand or imported from a CSV file.',
            'Directory people are end users. They are separate from console administrator accounts.',
        ],
        'related' => [['People', 'admin.directory.users.index'], ['Groups', 'admin.directory.groups.index'], ['Computers', 'admin.directory.computers.index'], ['Sources and sign-in', 'admin.directory.sources.index']],
    ],

    'admin.directory.users.index' => [
        'purpose' => 'List, search and add the end users of your organization, and organize them into units.',
        'actions' => [
            'Search by name, user name, email, employee id or department, and filter by status and by where the person comes from.',
            'Export CSV downloads the people list.',
            'Click a user name to open the person page.',
            'Add a person: fill in the form (user name is required) and press "Add person". Needs directory manage permission.',
            'Import from CSV opens the import page.',
            'Units: create a unit (optionally inside another unit) or delete a unit that was created in DMS.',
        ],
        'sees' => [
            'In Modern view: contacts layout: tiles on the overview, contacts grouped by letter on People, folder cards for groups, machine cards for computers, and grouped settings rows for sources.',
            'Columns: user name, name, department, unit, status and where the person comes from.',
            'Status badge: active (green), suspended (amber), disabled (gray), deleted (red).',
            'From: "DMS" means added here; "Directory server" means synchronized from an external directory.',
            'The default filter shows everyone except deleted people. Choose "Everything" to include them.',
        ],
        'know' => [
            'The add forms and unit tools only appear if you have directory manage permission.',
            'Units are folders for people, groups and computers, for example by site or lab. They can be nested.',
            'Units that come from a directory server cannot be deleted here.',
        ],
        'related' => [['Directory overview', 'admin.directory.index'], ['Groups', 'admin.directory.groups.index'], ['Import people', 'admin.directory.users.import']],
    ],

    'admin.directory.users.show' => [
        'purpose' => 'View and edit one person of the directory, change their status and see their groups.',
        'actions' => [
            'Edit user name, full name, email, employee id, department, job title, location and unit, then press Save.',
            'Add extra details as lines of "name = value" in the More details box.',
            'Link the person to a console administrator account, or choose "not an administrator".',
            'Status buttons: Make active, Suspend, Disable or Mark deleted (the current status is hidden).',
            'Click a group name to open that group.',
        ],
        'sees' => [
            'In Modern view: contacts layout: tiles on the overview, contacts grouped by letter on People, folder cards for groups, machine cards for computers, and grouped settings rows for sources.',
            'A yellow note when the person comes from a directory server. It also shows the last sync and how many syncs in a row did not find the person.',
            'The help text under the title shows the current status and since when.',
            'Groups: every group the person is in, including groups reached through nested groups.',
        ],
        'know' => [
            'People from a directory server are read-only here. Change them in the source directory; the next sync updates DMS.',
            'Suspended means temporarily blocked. Disabled means left or no longer allowed. Deleted is kept as a record and hidden from lists.',
            'Marking a person as deleted asks for confirmation. Editing needs directory manage permission.',
        ],
        'related' => [['People', 'admin.directory.users.index'], ['Groups', 'admin.directory.groups.index'], ['Directory overview', 'admin.directory.index']],
    ],

    'admin.directory.users.import' => [
        'purpose' => 'Add or update many people at once from a CSV file or pasted CSV text.',
        'actions' => [
            'Choose a CSV file (up to 2 MB, 5000 people) or paste the contents into the text box.',
            'Preview checks the data and shows what would happen. Nothing is changed.',
            'Import applies the changes.',
            'Back returns to the people list.',
        ],
        'sees' => [
            'The list of known column names. The first row of your file must name the columns.',
            'After a preview or import: how many people are to be added, updated or skipped.',
            'A list of errors (first 50 shown), for example rows that could not be read.',
        ],
        'know' => [
            'Only the "username" column is required. Use the "ou" column for a unit path such as /Site/Lab 1; missing units are created.',
            'People are matched by user name. People that come from a directory server are never changed by an import.',
            'Always run Preview first. After a preview the pasted text is kept so you can import it unchanged.',
        ],
        'related' => [['People', 'admin.directory.users.index'], ['Directory overview', 'admin.directory.index']],
    ],

    'admin.directory.groups.index' => [
        'purpose' => 'List and create groups of people, computers and other groups.',
        'actions' => [
            'Search groups by name.',
            'Click a group name to open it.',
            'Create a group: name, type (static or dynamic) and description. Needs directory manage permission.',
            'For a dynamic group, set the rule: choose "all" or "any" must match, then up to two conditions (attribute, operator, value).',
        ],
        'sees' => [
            'In Modern view: contacts layout: tiles on the overview, contacts grouped by letter on People, folder cards for groups, machine cards for computers, and grouped settings rows for sources.',
            'Columns: group, type, number of members and where it comes from.',
            'Static: you choose the members. Dynamic (rule): a rule fills the group automatically, for example department equals Science.',
            'From: "DMS" or "Directory server".',
        ],
        'know' => [
            'The New group form only appears with directory manage permission.',
            'Unused rule rows (attribute left as "unused") are ignored.',
        ],
        'related' => [['People', 'admin.directory.users.index'], ['Computers', 'admin.directory.computers.index'], ['Directory overview', 'admin.directory.index']],
    ],

    'admin.directory.groups.show' => [
        'purpose' => 'View and edit one group, its rule and its members.',
        'actions' => [
            'Change name and description, and for a dynamic group the rule, then press Save.',
            'Remove a member (static groups only).',
            'Add a person, a computer or another group (nested) to a static group.',
            'Delete group, after a confirmation.',
            'Click a member or a parent group to open it.',
        ],
        'sees' => [
            'In Modern view: contacts layout: tiles on the overview, contacts grouped by letter on People, folder cards for groups, machine cards for computers, and grouped settings rows for sources.',
            'The help text under the title says static or dynamic and the total number of people, counting nested groups.',
            'Members: people, groups ("Group: ...") and computers ("Computer: ...").',
            '"Also a member of" lists groups that contain this group.',
            'A yellow note when the group comes from a directory server.',
        ],
        'know' => [
            'Groups from a directory server are read-only; membership follows the source directory.',
            'Members of a dynamic group cannot be added or removed by hand; change the rule instead.',
            'Editing needs directory manage permission.',
        ],
        'related' => [['Groups', 'admin.directory.groups.index'], ['People', 'admin.directory.users.index'], ['Computers', 'admin.directory.computers.index']],
    ],

    'admin.directory.computers.index' => [
        'purpose' => 'List the computer objects of your organization and tie each one to an enrolled, managed device.',
        'actions' => [
            'Search computers by name.',
            'Link by host name matches directory computers to enrolled devices that have the same host name.',
            'Pick a device in the Linked device column and press Save to link a computer by hand, or choose "none" to unlink.',
            'Add a computer: name, optional linked device and unit.',
        ],
        'sees' => [
            'In Modern view: contacts layout: tiles on the overview, contacts grouped by letter on People, folder cards for groups, machine cards for computers, and grouped settings rows for sources.',
            'Columns: computer (with operating system), unit, status, linked device and where it comes from.',
            'Linked device: the managed machine this directory entry belongs to.',
        ],
        'know' => [
            'Adding, linking and auto-linking need directory manage permission. Without it you only see the linked host name.',
            'Linking only ties records together. It does not enrol or change the machine.',
        ],
        'related' => [['Directory overview', 'admin.directory.index'], ['Groups', 'admin.directory.groups.index'], ['Local admin passwords', 'admin.directory.laps.index']],
    ],

    'admin.directory.sources.index' => [
        'purpose' => 'Optional connections to a directory server or single sign-on, and the policy for sign-in and privileged access.',
        'actions' => [
            'Configure opens the settings of a source on the Integrations pages.',
            'Preview (directory server) shows what a sync would change without changing anything.',
            'Sync now (directory server) runs a synchronization.',
            'Add or change in Settings > Integrations opens the integrations page.',
            'Save policy stores the sign-in and privileged access policy below.',
        ],
        'sees' => [
            'In Modern view: contacts layout: tiles on the overview, contacts grouped by letter on People, folder cards for groups, machine cards for computers, and grouped settings rows for sources.',
            'Each source: name, type (directory server read-only sync, or single sign-on with OpenID Connect), state, last check time and last error.',
            'For a directory server: the result of the last sync (people, groups, computers) or why it stopped, and the preview details.',
            'For single sign-on: the redirect address to register at your identity provider.',
            'Policy: local password sign-in, longest temporary admin period, and minutes until a shown password is changed.',
        ],
        'know' => [
            'All of this is optional. DMS works without any source.',
            'Preview and Sync now need directory manage permission.',
            'The "allow local password sign-in" setting can only be changed by a platform administrator.',
            'When local password sign-in is off, only platform administrators with MFA can still sign in locally (break-glass); everyone else uses single sign-on.',
        ],
        'related' => [['Integrations', 'admin.integrations.index'], ['Directory overview', 'admin.directory.index'], ['Local admin passwords', 'admin.directory.laps.index'], ['Temporary admin rights', 'admin.directory.access.index']],
    ],

    'admin.directory.laps.index' => [
        'purpose' => 'DMS sets a different random password for a local administrator account on each computer, keeps it encrypted and changes it again after use.',
        'actions' => [
            'Open a row to see the account, show the password or change it.',
            'Approve or Reject pending requests to show a password (with an optional note). Needs approve permission.',
            'Manage a local administrator account: pick a computer, give the account name and optionally how often to change (hours), then press "Start managing". Needs directory manage permission.',
        ],
        'sees' => [
            'In Modern view: key cards or boarding passes with status, times and the approval buttons.',
            'Columns: computer, account, status, when the password was last changed and when the next change is due.',
            'Status: ok (green), pending or rotating (amber), failed (red) with the last error shown under it.',
            'A "Waiting for your decision" box with requests and the reason given.',
        ],
        'know' => [
            'Use a dedicated account that DMS owns. The account must already exist on the computer; DMS only changes its password.',
            'The built-in Administrator account is not treated specially. Name it explicitly if you want it managed.',
            'Windows LAPS needs Active Directory or Entra, so DMS does this itself.',
        ],
        'related' => [['Directory overview', 'admin.directory.index'], ['Temporary admin rights', 'admin.directory.access.index'], ['Sources and sign-in', 'admin.directory.sources.index']],
    ],

    'admin.directory.laps.show' => [
        'purpose' => 'Status of one managed local administrator password, and the place to show it or change it.',
        'actions' => [
            'Show password: enter a reason and confirm with your password. The password appears once.',
            'Change password now sets a new random password, applied the next time the computer checks in.',
            'Back to the list.',
        ],
        'sees' => [
            'In Modern view: key cards or boarding passes with status, times and the approval buttons.',
            'The help text under the title: status, when it was last changed and the generation number.',
            'An amber box with the password after a successful reveal.',
            'Messages such as "No password is stored yet" or that your password was not accepted.',
        ],
        'know' => [
            'Showing a password needs the permission to reveal local administrator passwords. Every reveal is recorded in the audit log.',
            'The password is shown once and is not stored on the page. DMS changes it again shortly after it was shown.',
            'Confirming with your own password is all it takes; nobody else has to approve.',
            'Change password now needs directory manage permission.',
        ],
        'related' => [['Local admin passwords', 'admin.directory.laps.index'], ['Sources and sign-in', 'admin.directory.sources.index'], ['Directory overview', 'admin.directory.index']],
    ],

    'admin.directory.access.index' => [
        'purpose' => 'Give someone administrator rights on one computer for a limited time, confirmed with your password and recorded in the audit trail.',
        'actions' => [
            'Give temporary rights: choose the computer, a directory person or an account name, minutes (5 to 1440), an optional ticket and the reason, confirm with your password, then "Give the rights". They are queued at once.',
            'Approve or Reject a request that was already waiting (confirm with your password; needs approve permission).',
            'Revoke now ends active rights; Cancel withdraws a request that is not active yet.',
        ],
        'sees' => [
            'Columns: computer, account, duration, why (with ticket, who asked and who decided), status and end time.',
            'Status: requested and revoking (amber), approved (blue), active (green), rejected, expired and revoked (gray), failed (red) with the error.',
        ],
        'know' => [
            'The computer removes the rights on time by itself. On a computer protected by DMS Freeze, a restart also removes them.',
            'The request form and Revoke/Cancel need the temporary admin rights manage permission.',
            'The longest allowed period is set on the Sources and sign-in page.',
        ],
        'related' => [['Directory overview', 'admin.directory.index'], ['Local admin passwords', 'admin.directory.laps.index'], ['Sources and sign-in', 'admin.directory.sources.index']],
    ],

    'admin.account.keys' => [
        'purpose' => 'Manage your own second sign-in steps for the console: security keys, passkeys and recovery codes.',
        'actions' => [
            'Add a key: type a name, enter your password and press the "Add key" button. Your browser then asks you to use the key.',
            'Remove a key: enter your password and press Remove (asks to confirm).',
            'Make new recovery codes: enter your password and press the button.',
        ],
        'sees' => [
            'In Modern view: a topology map of your network (hub, switches, subnets), a radar of unknown devices, a rack of switches with port lights, a switchboard of remote sessions, an ID badge for your profile, a keychain for your security keys, and a vault for endpoint backups.',
            'Registered keys with name, date added and when last used.',
            'The number of unused recovery codes.',
            'A yellow box with new recovery codes after they are made.',
            'A message if your browser does not support security keys.',
        ],
        'know' => [
            'You can register several keys. Keep a spare.',
            'Recovery codes work once each and are shown only once. Making new codes cancels the old ones.',
            'The authenticator app and recovery codes keep working next to keys.',
        ],
        'related' => [['My profile', 'admin.profile'], ['Directory overview', 'admin.directory.index']],
    ],

    'admin.access.users' => [
        'purpose' => 'Manage console administrator and staff accounts and the roles each one has.',
        'actions' => [
            'Add User opens a form: full name, email, password with confirmation, an "activate immediately" box and roles.',
            'Gallery and Table switch the display of the user list.',
            'Edit User on a card changes name, email, a new password, active status and roles, then Save User.',
            'Delete User removes the account and its access immediately, after a confirmation.',
        ],
        'sees' => [
            'In Modern view: each badge is an account; press Edit User to flip it open.',
            'Counters: total users, active, inactive, platform users and super admins.',
            'Each card: name, email, active or inactive badge, scope (Platform or Tenant, or Global when not multi-tenant), number of roles and role names.',
            'A red "super-admin" tag for users that hold the super-admin role.',
        ],
        'know' => [
            'Only Super Admins can open this page and change user accounts. The "View users and roles" and "Change users and roles" permissions give another role nothing here.',
            'You cannot delete or deactivate your own account.',
            'At least one active platform super-admin must always remain.',
            'Only roles from the same scope as the user can be assigned. Inactive users fail every permission check.',
        ],
        'related' => [['Roles', 'admin.access.roles'], ['My profile', 'admin.profile'], ['Settings', 'admin.settings']],
    ],

    'admin.access.roles' => [
        'purpose' => 'Create roles and decide which permissions each role carries.',
        'actions' => [
            'Open the create tab, then give a name and a slug, pick the permissions and press the Create Role button.',
            'On a role card, open Edit Permissions, tick or untick permissions and press the Save Permissions button.',
            'Delete Role removes the role from all users who have it, after a confirmation.',
            'Open Users shows the accounts that hold roles.',
        ],
        'sees' => [
            'In Modern view: open Edit Permissions on a card to tick or untick permissions.',
            'Counters: total roles, custom roles, protected roles and role assignments.',
            'Each card: name, slug, number of users with the role and the permissions grouped by area.',
            'A note on the super-admin card that it cannot be edited.',
        ],
        'know' => [
            'Only Super Admins can open this page and change roles. The "View users and roles" and "Change users and roles" permissions give another role nothing here.',
            'The super-admin role has fixed full access. It cannot be edited or deleted.',
            'A slug uses lowercase letters, numbers, dots, dashes or underscores and must be unique.',
            'Keep roles small and specific. Changes take effect for all users with the role.',
        ],
        'related' => [['Users', 'admin.access.users'], ['Settings', 'admin.settings']],
    ],

    'admin.settings' => [
        'purpose' => 'General settings for security, environment and operations of the console.',
        'actions' => [
            'Open Branding goes to the branding page.',
            'Endpoint Intelligence: switch the whole Endpoint Intelligence area on or off and save.',
            'Login lockout policy: require MFA for all admin logins, verify new IP/device, set maximum attempts and lockout minutes, then save.',
            'Enforce HTTPS App URL: set the HTTPS address and optionally secure cookies (platform administrator only).',
            'Environment Posture: disable debug mode and use secure session cookies (platform administrator only).',
            'Emergency Kill Switch: halt or restore new command dispatch. It asks for your password and a typed phrase.',
            'Ops settings: retries, backoff, allowed script hashes, cleanup on device delete and package download URL mode.',
            'Enrollment: generate an enrollment token with an expiry in hours.',
        ],
        'sees' => [
            'In Modern view: meters on top show your security posture; each strip below saves on its own, and changed strips glow amber until saved.',
            'Counters for signature bypass, Endpoint Intelligence, APP URL TLS, debug mode and session cookie. Amber means a weaker setting.',
            'Kill switch state: "Dispatch Active" or "Dispatch Halted".',
        ],
        'know' => [
            'The HTTPS and environment values are stored in platform settings. The .env file is not changed, and the environment name itself cannot be changed here.',
            'The kill switch and operations settings need the "Create and run jobs" permission. Enrollment tokens need the "Change devices" permission.',
            'With Endpoint Intelligence off, its menu entries are hidden and its pages redirect to the overview.',
            'Run commands only if their script hash is allowed, unless auto-allow is ticked.',
        ],
        'related' => [['All settings', 'admin.settings.all'], ['Branding', 'admin.settings.branding'], ['Organization', 'admin.settings.organization'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.settings.all' => [
        'purpose' => 'One page that lists every settings screen of every module, grouped by what you want to do.',
        'actions' => [
            'Type in the filter box to narrow the list. It matches names, descriptions and keywords.',
            'Click an entry to open that settings page.',
            'The Search button opens the command search.',
        ],
        'sees' => [
            'Cards by category, each with its settings pages and a short description.',
            'A category with a pending note has nothing to show yet.',
            '"No setting matches that filter" when the filter finds nothing.',
        ],
        'know' => [
            'The page is read-only. It only links to existing pages.',
            'You only see pages your permissions allow. If nothing shows, ask for a role with settings access.',
        ],
        'related' => [['Organization', 'admin.settings.organization'], ['Integrations', 'admin.integrations.index'], ['Branding', 'admin.settings.branding']],
    ],

    'admin.settings.branding' => [
        'purpose' => 'Set the name, logo and colors used across the console, sign-in, public forms, error pages and e-mails.',
        'actions' => [
            'Edit project name and tagline.',
            'Pick primary, accent, background and sidebar colors with the color picker or by typing a hex value.',
            'Set the global corner radius (0 to 32 px).',
            'Upload a logo and a favicon, or tick "Remove current".',
            'Tick "Reset to default look" and press Save Branding to go back to the defaults.',
            'Under Wallpaper, choose the picture behind the modern view and the sign-in page: the painting, Golden hour, Night lake, or upload your own (PNG, JPEG or WebP, at most 25 MB).',
            'Under Menus, choose whether the dock of app icons stays icons only or opens on hover, and whether the menu of the open app is always open, icons only or opens on hover.',
            'Back to Settings.',
        ],
        'sees' => [
            'In Modern view: change the name, logo, colors, wallpaper or menus and watch the brand book and the previews of every place your brand appears change; a preview lights up when your change reaches it. Press Save Branding to apply it for everyone.',
            'The Current Assets box shows the logo and favicon in use, or says none is uploaded.',
        ],
        'know' => [
            'Until a project name is set here, the organization name (or DMS) is used.',
            'Text and buttons are kept readable whatever colors you choose.',
            'The change applies to all administrators, so check the sign-in page after saving.',
            'The wallpaper and the menus are the same for everyone; a picture someone chose earlier in their own browser is not kept, so upload it here.',
        ],
        'related' => [['Organization', 'admin.settings.organization'], ['All settings', 'admin.settings.all']],
    ],

    'admin.settings.organization' => [
        'purpose' => 'Basic facts about your organization, plus optional presets for network forms.',
        'actions' => [
            'Set organization name and support contact.',
            'Choose a time zone and default language, or leave them on the server default.',
            'Fill optional network presets: preferred and alternate DNS server, example IPv4 address and default gateway.',
            'Save.',
        ],
        'sees' => [
            'In Modern view: the passport card shows your organization as you type; fill in the pages beside it and press Save.',
            'A yellow note if you can only view the values.',
            'Field errors under the field that failed validation.',
        ],
        'know' => [
            'Everything here is optional and can be changed at any time.',
            'Changing values needs the platform administrator permission. Others can only view.',
            'The network presets only pre-fill the DNS and IP policy forms. They do not change any device.',
        ],
        'related' => [['Integrations', 'admin.integrations.index'], ['All settings', 'admin.settings.all']],
    ],

    'admin.settings.certificates.index' => [
        'purpose' => 'Check the certificates that let devices and browsers trust this server, and download the root certificate.',
        'actions' => [
            'Download the root CA (PEM) to install on devices.',
            'Issue new certificate: renew the server certificate and optionally change its host names (one per line). Needs your password.',
            'Rotate issuing CA: create a new issuing CA signed by the root and re-issue the server certificate. Needs your password.',
            'Mutual TLS: choose Off, Optional or Required and save. Needs your password.',
            'Create the agent trust root: shown only while none exists. Needs your password and is audited.',
            'Agent code signing: Replace the code-signing certificate (needs your password, audited) and save an optional timestamp server address.',
        ],
        'sees' => [
            'In Modern view: each key is a certificate. The ring fills with the days left; amber means under 30 days, rose means expired or missing.',
            'Agent trust root card: key id, fingerprint, the one-time offer window and how many devices do not trust the root yet.',
            'Agent code signing card: the certificate this server signs agents with (subject, thumbprint, valid until, created) and how many PCs trust it.',
            'Trust mode: internal CA generated by DMS, imported CA, public/ACME managed by the reverse proxy, or not configured.',
            'Cards for Root CA, Issuing CA and Server certificate with subject, valid until, days left and SHA-256 fingerprint.',
            'Amber warning boxes, for example for a certificate close to expiry.',
            'Active device certificates and a table of recent ones.',
        ],
        'know' => [
            'Needs the platform administrator permission.',
            'The agent code-signing certificate is made by this server and signs the agents it builds. PCs trust it for code signing only. It gives a verified publisher on your PCs and tamper evidence; it does not improve SmartScreen or antivirus reputation.',
            'The agent trust root must exist before you build an installer: without it no agent can run a job (E_SIG_UNKNOWN_KID). The install creates it. PCs installed before it existed must be reinstalled with a new installer.',
            'Browsers on PCs without the root certificate show a certificate warning. That is expected.',
            'Compare the fingerprint with the downloaded file before trusting it.',
            'Rotating the issuing CA is only possible when the root key is stored on this server.',
            'Mutual TLS is off by default. The current agent does not use a client certificate yet; the server side is prepared. Not verified on hardware.',
            'The server TLS key for the reverse proxy is written unencrypted to the shown folder. Keep it private.',
        ],
        'related' => [['All settings', 'admin.settings.all']],
    ],

    'admin.integrations.index' => [
        'purpose' => 'Connect DMS to outside services such as mail, syslog, webhooks, directory server, single sign-on, backup targets and others.',
        'actions' => [
            'Test sends a test through an integration.',
            'Enable or Disable turns an integration on or off.',
            'Configure opens its settings.',
            'Delete removes an integration (only possible while it is disabled).',
            'Add on a connector card creates a new integration.',
            'Notification routing: tick which integrations receive which events, then Save routing.',
            'Retry on a failed delivery in the delivery log.',
            'Organization settings opens the organization page.',
        ],
        'sees' => [
            'In Modern view: a lit cable means the module is connected to DMS. Open a module to test or change it; tick a crosspoint to send an event to that integration.',
            'State badge: Enabled (green), Partly working (amber, the last check or delivery failed), Disabled (gray), Not configured.',
            'Notes such as "paused until" after repeated failures, and the last error.',
            'For AI model integrations, a license hint. It is guidance, not legal advice, and DMS ships no model weights.',
            'Delivery log of the last 50 messages with status delivered, pending or dead, number of tries and the error.',
            'A red banner when deliveries gave up after repeated failures.',
        ],
        'know' => [
            'Needs the settings manage permission.',
            'Every integration is optional. DMS keeps working when one is down. Messages are queued and retried.',
            'Only enabled integrations receive routed events.',
            'Which connectors are listed depends on this installation. Some may not have been verified against real services.',
        ],
        'related' => [['Organization', 'admin.settings.organization'], ['Sources and sign-in', 'admin.directory.sources.index'], ['All settings', 'admin.settings.all']],
    ],

    'admin.integrations.create' => [
        'purpose' => 'Add a new integration of the chosen connector type.',
        'actions' => [
            'Fill in the name and the connector fields. Required fields are marked with a star.',
            'Save creates the integration.',
            'Cancel or Back to Integrations leaves without saving.',
        ],
        'sees' => [
            'The fields differ per connector. Hints appear under many fields.',
            'The connector description is shown as the help text in the header.',
        ],
        'know' => [
            'Saving does not switch the integration on. Test it first from the Integrations page, then enable it.',
            'Secret values are stored encrypted and are never shown again after saving.',
            'Needs the settings manage permission.',
        ],
        'related' => [['Integrations', 'admin.integrations.index'], ['Organization', 'admin.settings.organization']],
    ],

    'admin.integrations.edit' => [
        'purpose' => 'Change the settings of an existing integration.',
        'actions' => [
            'Change the name and fields, then Save.',
            'Leave a secret field blank to keep the saved value, or tick "Remove the saved value".',
            'Cancel or Back to Integrations leaves without saving.',
        ],
        'sees' => [
            'Current values. Secret fields show "Saved - leave blank to keep" instead of the value.',
            'Hints and field errors under the fields.',
        ],
        'know' => [
            'Saving does not change whether the integration is enabled. Use Test, Enable and Disable on the Integrations page.',
            'Secret values are stored encrypted and never shown again.',
            'Needs the settings manage permission.',
        ],
        'related' => [['Integrations', 'admin.integrations.index'], ['Sources and sign-in', 'admin.directory.sources.index']],
    ],

    'admin.profile' => [
        'purpose' => 'Your own account: name, email, language, time zone, avatar, password and two-step sign-in with an authenticator app.',
        'actions' => [
            'Edit full name, email, time zone, language and bio, upload or remove an avatar, then Save. To set a new password, give your current password, then a new one of at least 12 characters with letters and numbers, and confirm it.',
            'Generate / Rotate Secret creates an authenticator setup secret.',
            'Show QR Code displays the code to scan with your authenticator app.',
            'Enable MFA: enter the 6-digit code from the app.',
            'Disable MFA: enter your current password.',
        ],
        'sees' => [
            'In Modern view: a topology map of your network (hub, switches, subnets), a radar of unknown devices, a rack of switches with port lights, a switchboard of remote sessions, an ID badge for your profile, a keychain for your security keys, and a vault for endpoint backups.',
            'Account card with your avatar, name and email.',
            'MFA badge: Enabled or Disabled, and a policy note that says whether MFA is required.',
            'Recovery codes in a yellow box, shown once after enabling.',
            'A red note if the stored MFA secret cannot be decrypted.',
        ],
        'know' => [
            'Generate a secret first, then enter a code from the app to enable.',
            'When the admin policy requires MFA, disabling and rotating are blocked to prevent lockout.',
            'Each recovery code works once. Keep them somewhere safe.',
            'For hardware keys and passkeys, use "My security keys".',
        ],
        'related' => [['My security keys', 'admin.account.keys'], ['Users', 'admin.access.users']],
    ],
];
