<?php

/*
 | Network visibility (docs/strategy/NETWORK.md). Discovery is done by the agents (they report their own interfaces and neighbour table, and
 | poll switches over SNMP); nothing here makes the server scan the network itself.
 */
return [
    // Queue the passive "report your interfaces and neighbour table" job for online devices that have not reported for this long. Reads only.
    'auto_discover' => (bool) env('NETWORK_AUTO_DISCOVER', true),
    'auto_discover_after_hours' => 24,

    // An address that was seen on the network but is not an enrolled device is "unknown" until a person decides; forgotten after this long without being seen.
    'unknown_visible_days' => 30,

    // A second MAC that answers for an address within this many minutes of the first is reported as an address conflict.
    'conflict_window_minutes' => 30,

    // Jobs: how long a poll or discovery job may wait for the agent. SNMP credentials are removed from the stored job as soon as the result is in.
    'job_ttl_minutes' => 15,

    // A device counts as a usable sensor or probe when it checked in this recently.
    'online_after_minutes' => 20,

    // Switch polling: never more often than this, whatever the switch asks for.
    'min_poll_interval_minutes' => 5,

    // OUI vendor names are NOT bundled (the IEEE registry terms were not verified for redistribution). An administrator imports the list.
    'oui_max_upload_kb' => 12288,
];
