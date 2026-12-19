<?php

/** Page help for Imaging (golden Windows images). Keys are route names. */
return [
    'admin.imaging.index' => [
        'purpose' => 'The library of standard Windows images that lab computers are re-imaged with. Each image has numbered versions.',
        'actions' => [
            'Create an image: a name (for example one per lab) and its architecture. Versions are added on the image page.',
            'Open an image to upload or register WIM files, add versions, confirm what an image is, approve or retire versions.',
            'Delete an unfinished or failed upload from the list of image files not used yet.',
        ],
        'sees' => [
            'In Modern view: a glass head with the page title, a setup pipeline with one lit next step, image discs, a departures board of re-images, a flight tracker for one deployment, and a readiness gauge.',
            'Every image with its latest version, the approved version and how many versions it has.',
            'Image files that are still uploading (with progress), being checked, checked and waiting, or failed (with the reason).',
        ],
        'know' => [
            'The setup checklist at the top shows the next step and server problems (scheduler not running, low disk space, plain HTTP).',
            'Only an approved version that is generalized (sysprep) and has no enrolled DMS agent inside can be deployed to computers (a sealed agent is fine).',
            'Unfinished uploads are deleted after 48 hours without progress.',
            'Re-imaging needs an active boot environment (WinPE) and replaces everything on the computer\'s Windows drive.',
        ],
        'related' => [['Boot environments', 'admin.imaging.boot'], ['Driver packs', 'admin.imaging.drivers'], ['All devices', 'admin.devices']],
    ],

    'admin.imaging.show' => [
        'purpose' => 'The versions of one Windows image, and adding new ones from WIM files.',
        'actions' => [
            'Upload a WIM file (sent in pieces; it continues after an interruption, also after closing the page: choose the same file again).',
            'Register a WIM copied to storage/app/imaging/incoming on the server (faster for very large files).',
            'Add a version: pick the checked file and the Windows edition inside it (an install.wim holds several editions).',
            'Confirm what an image is when DMS could not read it: generalized or not, and whether a DMS agent is inside (none, sealed or enrolled).',
            'Approve a version to make it deployable; set how many pilot computers must succeed first; retire or delete versions.',
        ],
        'sees' => [
            'In Modern view: you see a disc label with the image name, a timeline of version cards (or lab, stick and key cards) with meters and capsule actions, and folding glass sheets for the forms.',
            'Per version: Windows edition and build, file size and the space it needs once applied, generalized state and where that came from, the Microsoft certificate that signs its boot files, and pilot progress.',
        ],
        'know' => [
            'DMS reads editions, builds and sizes from every WIM itself. Looking inside the image (generalized state, agent, boot signer) needs wimlib on the server, which the Docker image includes.',
            'A state DMS read from the image cannot be overridden by hand.',
            'Deploying an image that is not generalized breaks the domain trust of every computer that gets it.',
            'An approved version cannot be deleted: retire it first.',
        ],
        'related' => [['Images', 'admin.imaging.index'], ['Boot environments', 'admin.imaging.boot']],
    ],

    'admin.imaging.boot' => [
        'purpose' => 'The WinPE that computers start from their own disk to re-image themselves, built by your organization with the Microsoft ADK.',
        'actions' => [
            'Upload boot.wim and boot.sdi of one build, then add them as a boot environment with its ADK version and boot signer.',
            'Activate a boot environment: it becomes the one computers of its architecture use, and the previous one is retired.',
            'Retire or delete boot environments that are not active.',
        ],
        'sees' => [
            'In Modern view: you see a rail of three stages, cartridge or pack cards with a lit mark for the active one, glass sheets for the forms and a capsule button for the main action.',
            'Each boot environment with its state, architecture, ADK version, boot signer and the storage and network drivers added to it.',
        ],
        'know' => [
            'DMS never ships WinPE. Build it with "dmsfreeze recovery build-winpe" on a Windows PC that has the ADK and its WinPE add-on.',
            'PCs that use the Windows UEFI CA 2023 boot files need a WinPE built with ADK 10.1.26100.2454 or later.',
            'If a computer\'s disk controller needs a driver Windows does not include (for example Intel VMD/RST), add it to WinPE, or re-imaging stops before anything is changed.',
        ],
        'related' => [['Images', 'admin.imaging.index'], ['Driver packs', 'admin.imaging.drivers']],
    ],

    'admin.imaging.drivers' => [
        'purpose' => 'Drivers DMS adds offline after applying an image, per computer model, so one image works on different hardware.',
        'actions' => [
            'Upload a zip of extracted driver folders (.inf files), then add it as a pack for a manufacturer, model and optional SKU.',
            'Stop using a pack, use it again, or delete it.',
        ],
        'sees' => [
            'In Modern view: you see a rail of three stages, cartridge or pack cards with a lit mark for the active one, glass sheets for the forms and a capsule button for the main action.',
            'The driver packs with the model they are for and how many drivers they contain.',
            'The models the agents report in your fleet, how many computers each has, and which pack covers them.',
        ],
        'know' => [
            'Use exactly the manufacturer and model names from the "Models in your fleet" list: matching ignores case but not spelling.',
            'Unsigned drivers are not added.',
        ],
        'related' => [['Images', 'admin.imaging.index'], ['Hardware', 'admin.assets.hardware']],
    ],

    'admin.imaging.deploy' => [
        'purpose' => 'Re-image computers with an approved image version. Each PC keeps its name, DMS record and groups and rejoins the domain by itself.',
        'actions' => [
            'Choose a group and/or single computers, then press "Check these computers": every PC is checked (agent and engine version, computer name, domain join, nothing else in progress).',
            'Confirm with a reason and the word REIMAGE. Optionally choose a start time (the image is downloaded now, the PC is re-imaged then), count the PCs as pilot computers, and install the protection engine again afterwards.',
        ],
        'sees' => [
            'In Modern view: you see a rail of three stages, cartridge or pack cards with a lit mark for the active one, glass sheets for the forms and a capsule button for the main action.',
            'The PCs that can be re-imaged, the ones skipped with the reason, and the driver pack each PC gets.',
        ],
        'know' => [
            'Everything on drive C: is replaced; other drives are not touched. BitLocker must be off.',
            'A version must pass its pilot computers before it may go to every PC.',
            'Re-imaging needs agent 1.8.0 and the protection engine 0.7.0 or newer on the PC, and an active boot environment.',
        ],
        'related' => [['Deployments', 'admin.imaging.deployments'], ['Images', 'admin.imaging.index']],
    ],

    'admin.imaging.deployments' => [
        'purpose' => 'Every re-image and capture with its state, newest first.',
        'actions' => ['Filter by state.', 'Open a deployment for its timeline, the WinPE report and Cancel.'],
        'sees' => [
            'In Modern view: a glass head with the page title, a setup pipeline with one lit next step, image discs, a departures board of re-images, a flight tracker for one deployment, and a readiness gauge.',
            'Per deployment: computer, image version or capture, state (downloading, downloaded, arming, restarting into WinPE, back, done, failed, stalled, canceled), when it was requested and when it starts.',
        ],
        'know' => [
            '"Stalled" means the PC did not come back within 6 hours after it restarted into WinPE: someone has to look at it (logs in \\DMSRecovery\\logs on the PC).',
            'A PC that failed before its disk was cleared keeps its old Windows.',
        ],
        'related' => [['Images', 'admin.imaging.index'], ['Group images', 'admin.imaging.assignments']],
    ],

    'admin.imaging.deployments.show' => [
        'purpose' => 'One re-image or capture: where it is, and what the WinPE runner did.',
        'actions' => ['Cancel it while the PC has not restarted into WinPE yet (an armed PC is told to withdraw the request).'],
        'sees' => [
            'In Modern view: a glass head with the page title, a setup pipeline with one lit next step, image discs, a departures board of re-images, a flight tracker for one deployment, and a readiness gauge.',
            'The timeline (requested, downloaded, armed, back, finished), the name given back, the domain join, the error if any, and every step of the WinPE report.',
        ],
        'know' => ['After the PC restarted into WinPE it can no longer be canceled.'],
        'related' => [['Deployments', 'admin.imaging.deployments']],
    ],

    'admin.imaging.assignments' => [
        'purpose' => 'The image each group (lab) should run, which PCs run it, and automatic replacement of the others.',
        'actions' => [
            'Give a group its image: the newest version that passed its pilot, or a pinned version.',
            'Turn on automatic replacement: a weekday (or every day), a start time and how many PCs per window.',
            'Re-image now opens the deploy page for the target version; Remove changes no computer.',
        ],
        'sees' => [
            'In Modern view: you see a disc label with the image name, a timeline of version cards (or lab, stick and key cards) with meters and capsule actions, and folding glass sheets for the forms.',
            'Per group: the target version and every PC with the version it runs, up to date, being re-imaged, different image, or why it cannot be re-imaged.',
        ],
        'know' => ['Which version a PC runs comes from the marker DMS writes when it re-images it; PCs installed another way show "not imaged by DMS".'],
        'related' => [['Deployments', 'admin.imaging.deployments'], ['Groups', 'admin.groups']],
    ],

    'admin.imaging.kits' => [
        'purpose' => 'USB sticks that put an approved image on new, empty or broken PCs and enrol them into a group.',
        'actions' => [
            'Create a kit: image version, group, name pattern, how many PCs and for how long, domain join, unattended wiping.',
            'Download the configuration (a new enrollment token each time) and the kit tool, then build the stick on a Windows PC with the ADK.',
            'Revoke a kit to stop its sticks from enrolling PCs.',
        ],
        'sees' => [
            'In Modern view: you see a disc label with the image name, a timeline of version cards (or lab, stick and key cards) with meters and capsule actions, and folding glass sheets for the forms.',
            'Each kit with its image, group, name pattern, how many PCs it enrolled and until when it is valid.',
        ],
        'know' => [
            'The configuration file contains an enrollment token: keep it like a password, and revoke the kit when a stick is lost.',
            'Without unattended wiping, someone at the PC types the number of the disk to erase.',
        ],
        'related' => [['Images', 'admin.imaging.index'], ['Boot environments', 'admin.imaging.boot']],
    ],

    'admin.imaging.sealed' => [
        'purpose' => 'Put the DMS agent inside a golden image without identity, so every PC made from the image enrols on its own with its own keys.',
        'actions' => [
            'Create a profile: the group the PCs join, how many PCs, how long it is valid, domain join, and whether a known PC keeps its record. You get the image token.',
            'Install a sealed agent on a fresh reference PC with the shown commands (installer with -Sealed), or seal an enrolled reference PC from here.',
            'Show the token again for another reference PC, or revoke the profile to stop every image that carries it.',
        ],
        'sees' => [
            'In Modern view: you see a disc label with the image name, a timeline of version cards (or lab, stick and key cards) with meters and capsule actions, and folding glass sheets for the forms.',
            'Each profile with its group, how many PCs enrolled with it, until when it is valid and its state.',
        ],
        'know' => [
            'The sealed agent stays silent on the reference PC; it enrols only after sysprep /generalize gave Windows a new identity and setup finished.',
            'The token is inside every image sealed with it: anyone with the image can enrol PCs into the group until the profile expires or is revoked.',
            'Keeping the record: a PC with the SMBIOS UUID and serial number of a device in the group that has been silent for 15 minutes takes that record back.',
            'When DMS itself re-images a PC (or a USB kit does), the seal is removed and DMS enrols the PC with its own token instead.',
        ],
        'related' => [['Images', 'admin.imaging.index'], ['USB kits', 'admin.imaging.kits']],
    ],

    'admin.imaging.readiness' => [
        'purpose' => 'What still keeps Imaging a pilot, measured from this installation\'s own records.',
        'actions' => ['Read each line: "Not yet" shows what is missing, with the numbers behind it.'],
        'sees' => [
            'In Modern view: a glass head with the page title, a setup pipeline with one lit next step, image discs, a departures board of re-images, a flight tracker for one deployment, and a readiness gauge.',
            'Ten criteria with Met or Not yet and the evidence: boot environment, approved version, re-images on a virtual and a physical PC, domain rejoin, capture, USB kit, failure rate, nothing stalled, HTTPS.',
        ],
        'know' => ['DMS never decides by itself that Imaging is ready: a person does, once every criterion holds.'],
        'related' => [['Deployments', 'admin.imaging.deployments']],
    ],
];
