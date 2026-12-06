<?php

return [
    // Below storage/app. Uploads, captures and registered files all live here.
    'storage_dir' => 'imaging',

    // Files an operator copied to the server by hand (scp, a share) and then registers on the Images page.
    'incoming_dir' => 'imaging/incoming',

    // One upload request carries at most this much (stays under the usual 100 MB proxy body limit).
    'chunk_bytes' => 64 * 1024 * 1024,

    // Largest file accepted (a full Windows image is 4 to 15 GB).
    'max_file_bytes' => (int) env('DMS_IMAGING_MAX_FILE_BYTES', 64 * 1024 * 1024 * 1024),

    // Downloads: when nginx fronts DMS, PHP only authorizes and nginx sends the file (Range included) from this internal location,
    // for example "/protected-imaging/" with `internal; alias <storage>/app/imaging/;`. Empty: PHP streams it (Range supported).
    'x_accel_prefix' => env('DMS_IMAGING_X_ACCEL_PREFIX', ''),

    // A file still "uploading" with no new chunk for this long is abandoned and deleted.
    'abandon_after_hours' => (int) env('DMS_IMAGING_ABANDON_AFTER_HOURS', 48),

    // Optional wimlib-imagex (Linux: package "wimlib"; included in the Docker image) to look inside images:
    // generalized state and whether the DMS agent is already installed. Without it those facts come from the capture or the admin.
    'wimlib_path' => env('DMS_IMAGING_WIMLIB', 'wimlib-imagex'),

    // An armed re-image whose PC has not enrolled again after this many hours is marked "stalled" (someone has to look at the PC).
    'stall_hours' => (int) env('DMS_IMAGING_STALL_HOURS', 6),

    // How long a re-imaged PC may take to enrol again with its one-time rebind token.
    'rebind_token_hours' => (int) env('DMS_IMAGING_REBIND_TOKEN_HOURS', 72),

    // Windows language and keyboard of re-imaged PCs (answer file), for example en-US, fr-FR, en-GB.
    'locale' => env('DMS_IMAGING_LOCALE', 'en-US'),
];
