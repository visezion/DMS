<?php

return [
    'admin.protection.recovery.respond' => [
        'purpose' => 'Shows the answer to a recovery challenge for one PC, so you can read it to the person standing at that PC.',
        'actions' => [
            'Read the answer to the person at the PC.',
            'Go back to Recovery codes and approvals to handle another request.',
        ],
        'sees' => [
            'The device the answer belongs to.',
            'The answer itself, produced from the challenge you entered.',
        ],
        'know' => [
            'Only people with the protection recovery permission can create an answer, and every answer is recorded.',
            'Do not copy the answer into chat or e-mail; give it only to the person at the PC.',
        ],
        'related' => [['Recovery codes and approvals', 'admin.protection.recovery'], ['Computers', 'admin.protection.devices']],
    ],
];
