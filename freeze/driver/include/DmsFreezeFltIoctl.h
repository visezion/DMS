/*
 * DMS Freeze volume filter: the control interface, shared by the driver and user mode.
 *
 * The control device is \\.\DmsFreezeFlt (kernel name \Device\DmsFreezeFltCtl). Only SYSTEM and Administrators can open it
 * (DRIVER_DESIGN.md section 6). Every IOCTL is METHOD_BUFFERED and read-only. No IOCTL reads or writes volume data or kernel memory.
 *
 * Which volumes are protected is not set through this interface: it is configured in the registry (DmsFreezeFlt.h,
 * "Configuration") and takes effect when the volume starts, normally at the next restart.
 */
#ifndef DMS_FREEZE_FLT_IOCTL_H
#define DMS_FREEZE_FLT_IOCTL_H

#define DMSFZ_CONTROL_DEVICE_USER_NAME L"\\\\.\\DmsFreezeFlt"

/* A device type in the range Microsoft reserves for vendors (0x8000 to 0xFFFF). */
#define DMSFZ_DEVICE_TYPE 0x8F5A

/* Raised when the layout of a structure below or the meaning of an IOCTL changes. 1: Phase 4 pass-through; 2: RAM overlay. */
#define DMSFZ_PROTOCOL_VERSION 2

/* Phase 4 builds only passed I/O through (protocol 1). No longer reported. */
#define DMSFZ_CAP_PASS_THROUGH_ONLY 0x00000001u
/* A configured volume is frozen: its writes go into a RAM overlay that is discarded when the volume stops (at restart). */
#define DMSFZ_CAP_RAM_OVERLAY 0x00000002u

#define IOCTL_DMSFZ_GET_STATUS CTL_CODE(DMSFZ_DEVICE_TYPE, 0x800, METHOD_BUFFERED, FILE_READ_ACCESS)
#define IOCTL_DMSFZ_GET_VOLUMES CTL_CODE(DMSFZ_DEVICE_TYPE, 0x801, METHOD_BUFFERED, FILE_READ_ACCESS)

#define DMSFZ_DRIVER_VERSION_CHARS 32

typedef struct _DMSFZ_DRIVER_STATUS {
    unsigned long StructSize;                         /* sizeof(DMSFZ_DRIVER_STATUS) */
    unsigned long ProtocolVersion;                    /* DMSFZ_PROTOCOL_VERSION */
    unsigned long Capabilities;                       /* DMSFZ_CAP_* */
    unsigned long AttachedVolumes;                    /* filter device objects currently in a volume stack */
    unsigned long AttachFailures;                     /* volumes left unfiltered because creating or attaching failed (fail open) */
    unsigned long long ReadsPassed;                   /* IRP_MJ_READ sent down unchanged (unprotected volumes), since the driver loaded */
    unsigned long long WritesPassed;                  /* IRP_MJ_WRITE sent down unchanged (unprotected volumes) */
    unsigned long long OtherRequestsPassed;           /* every other request sent down unchanged */
    wchar_t DriverVersion[DMSFZ_DRIVER_VERSION_CHARS]; /* NUL-terminated, for example L"0.2.0-phase5" */
} DMSFZ_DRIVER_STATUS;

/* State of one filtered volume in this session. */
#define DMSFZ_VOLUME_PASS_THROUGH 0u      /* not configured: every request goes down unchanged */
#define DMSFZ_VOLUME_PROTECTED 1u         /* configured and frozen: writes are redirected into the overlay */
#define DMSFZ_VOLUME_PROTECTION_FAILED 2u /* configured, but the overlay could not be set up: passing through (fail open), see LastError */

/* Overlay usage level (the storage engine's levels). */
#define DMSFZ_OVERLAY_NORMAL 0u
#define DMSFZ_OVERLAY_WARNING 1u
#define DMSFZ_OVERLAY_CRITICAL 2u
#define DMSFZ_OVERLAY_EXHAUSTED 3u          /* every write fails with STATUS_DISK_FULL; the baseline is never written */

#define DMSFZ_MAX_VOLUMES 16
#define DMSFZ_INSTANCE_ID_CHARS 200

typedef struct _DMSFZ_VOLUME_STATUS {
    wchar_t InstanceId[DMSFZ_INSTANCE_ID_CHARS]; /* the volume's device instance id, for example STORAGE\VOLUME\{...}#0000000000100000 */
    unsigned long State;                         /* DMSFZ_VOLUME_* */
    unsigned long Level;                         /* DMSFZ_OVERLAY_* (protected volumes) */
    long LastError;                              /* NTSTATUS of a failed protection setup, otherwise 0 */
    unsigned long SectorSize;
    unsigned long long VolumeBytes;
    unsigned long long OverlayMaxBytes;
    unsigned long long OverlayUsedBytes;
    unsigned long long WritesRedirected;         /* write requests absorbed by the overlay */
    unsigned long long WritesFailed;             /* write requests that failed, for example with the overlay full */
    unsigned long long ReadsServed;              /* read requests answered from the overlay view */
} DMSFZ_VOLUME_STATUS;

typedef struct _DMSFZ_VOLUME_LIST {
    unsigned long StructSize;                    /* sizeof(DMSFZ_VOLUME_LIST) */
    unsigned long Count;                         /* entries filled in Volumes */
    DMSFZ_VOLUME_STATUS Volumes[DMSFZ_MAX_VOLUMES];
} DMSFZ_VOLUME_LIST;

#endif /* DMS_FREEZE_FLT_IOCTL_H */
