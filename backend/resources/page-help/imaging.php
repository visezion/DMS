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
            'Every image with its latest version, the approved version and how many versions it has.',
            'Image files that are still uploading (with progress), being checked, checked and waiting, or failed (with the reason).',
        ],
        'know' => [
            'Only an approved version that is generalized (sysprep) and has no DMS agent inside can be deployed to computers.',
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
            'Confirm what an image is when DMS could not read it: generalized or not, DMS agent inside or not.',
            'Approve a version to make it deployable; set how many pilot computers must succeed first; retire or delete versions.',
        ],
        'sees' => [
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
        'purpose' => 'The WinPE that computers start from their own disk to re-image themselves, built by your organisation with the Microsoft ADK.',
        'actions' => [
            'Upload boot.wim and boot.sdi of one build, then add them as a boot environment with its ADK version and boot signer.',
            'Activate a boot environment: it becomes the one computers of its architecture use, and the previous one is retired.',
            'Retire or delete boot environments that are not active.',
        ],
        'sees' => [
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
            'The driver packs with the model they are for and how many drivers they contain.',
            'The models the agents report in your fleet, how many computers each has, and which pack covers them.',
        ],
        'know' => [
            'Use exactly the manufacturer and model names from the "Models in your fleet" list: matching ignores case but not spelling.',
            'Unsigned drivers are not added.',
        ],
        'related' => [['Images', 'admin.imaging.index'], ['Hardware', 'admin.assets.hardware']],
    ],
];
