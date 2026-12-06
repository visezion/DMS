/*
 * DMS Freeze volume filter: the control interface, shared by the driver and user mode.
 *
 * The control device is \\.\DmsFreezeFlt (kernel name \Device\DmsFreezeFltCtl). Only SYSTEM and Administrators can open it
 * (DRIVER_DESIGN.md section 6). Every IOCTL is METHOD_BUFFERED. The two status IOCTLs are read-only; IOCTL_DMSFZ_SET_NEXT_STATE
 * (FILE_WRITE_ACCESS) writes the control block of one volume and nothing else. No IOCTL reads or writes volume data or kernel memory.
 *
 * Which volumes are protected is not set through this interface: it is configured in the registry (DmsFreezeFlt.h,
 * "Configuration") and takes effect when the volume starts, normally at the next restart. The contract of protocol 3 is
 * freeze/docs/PHASE6_DESIGN.md.
 */
#ifndef DMS_FREEZE_FLT_IOCTL_H
#define DMS_FREEZE_FLT_IOCTL_H

#define DMSFZ_CONTROL_DEVICE_USER_NAME L"\\\\.\\DmsFreezeFlt"

/* A device type in the range Microsoft reserves for vendors (0x8000 to 0xFFFF). */
#define DMSFZ_DEVICE_TYPE 0x8F5A

/* Raised when the layout of a structure below or the meaning of an IOCTL changes. 1: Phase 4 pass-through; 2: RAM overlay;
 * 3: layout, pass-through extents, control block, disk overlay with encryption, system volume. */
#define DMSFZ_PROTOCOL_VERSION 3

/* Phase 4 builds only passed I/O through (protocol 1). No longer reported. */
#define DMSFZ_CAP_PASS_THROUGH_ONLY 0x00000001u
/* A configured volume is frozen: its writes go into a RAM overlay that is discarded when the volume stops (at restart). */
#define DMSFZ_CAP_RAM_OVERLAY 0x00000002u
/* The overlay can live on a raw extent of the protected volume (the layout's overlay extents). */
#define DMSFZ_CAP_DISK_OVERLAY 0x00000004u
/* The driver can protect the system volume (boot start, no paged memory or blocking allocation in the write path). */
#define DMSFZ_CAP_SYSTEM_VOLUME 0x00000008u
/* Reads and writes inside the layout's extents go to the device unchanged even while the volume is frozen. */
#define DMSFZ_CAP_PASS_THROUGH_RANGES 0x00000010u
/* The persistent control block decides the mode of each boot; IOCTL_DMSFZ_SET_NEXT_STATE changes the next one. */
#define DMSFZ_CAP_CONTROL_BLOCK 0x00000020u
/* A disk overlay is encrypted with a key that exists only in non-paged memory for this boot. */
#define DMSFZ_CAP_OVERLAY_ENCRYPTION 0x00000040u

#define IOCTL_DMSFZ_GET_STATUS CTL_CODE(DMSFZ_DEVICE_TYPE, 0x800, METHOD_BUFFERED, FILE_READ_ACCESS)
#define IOCTL_DMSFZ_GET_VOLUMES CTL_CODE(DMSFZ_DEVICE_TYPE, 0x801, METHOD_BUFFERED, FILE_READ_ACCESS)
/* Commits the mode of the NEXT boot in the volume's control block (any time, frozen or not). 0x8F5AA040. */
#define IOCTL_DMSFZ_SET_NEXT_STATE CTL_CODE(DMSFZ_DEVICE_TYPE, 0x810, METHOD_BUFFERED, FILE_WRITE_ACCESS)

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
    wchar_t DriverVersion[DMSFZ_DRIVER_VERSION_CHARS]; /* NUL-terminated, for example L"0.3.0-phase6" */
} DMSFZ_DRIVER_STATUS;

/* State of one filtered volume in this session. */
#define DMSFZ_VOLUME_PASS_THROUGH 0u      /* not configured, or configured and thawed this session: every request goes down unchanged */
#define DMSFZ_VOLUME_PROTECTED 1u         /* configured and frozen: writes are redirected into the overlay */
#define DMSFZ_VOLUME_PROTECTION_FAILED 2u /* configured, but the overlay or the layout could not be used: passing through (fail open), see LastError and Flags */

/* Overlay usage level (the storage engine's levels). */
#define DMSFZ_OVERLAY_NORMAL 0u
#define DMSFZ_OVERLAY_WARNING 1u
#define DMSFZ_OVERLAY_CRITICAL 2u
#define DMSFZ_OVERLAY_EXHAUSTED 3u          /* every write fails with STATUS_DISK_FULL; the baseline is never written */

/* DMSFZ_VOLUME_STATUS.OverlayType */
#define DMSFZ_OVERLAY_TYPE_NONE 0u
#define DMSFZ_OVERLAY_TYPE_RAM 1u
#define DMSFZ_OVERLAY_TYPE_DISK 2u

/* DMSFZ_VOLUME_STATUS.Flags */
#define DMSFZ_VOLFLAG_SYSTEM_VOLUME 0x00000001u    /* the layout marks this as the system volume */
#define DMSFZ_VOLFLAG_BOOT_VOLUME 0x00000002u      /* system volume started by a boot-start driver (before PnP finished enumerating) */
#define DMSFZ_VOLFLAG_LAYOUT_PRESENT 0x00000004u   /* a Layout value exists for this volume (valid or not) */
#define DMSFZ_VOLFLAG_OVERLAY_ENCRYPTED 0x00000008u
#define DMSFZ_VOLFLAG_LAYOUT_INVALID 0x00000010u   /* the Layout value failed validation: the volume passes through */
#define DMSFZ_VOLFLAG_CONTROL_FAILSAFE 0x00000020u /* no valid control slot: the fail-safe default (frozen) was used */
#define DMSFZ_VOLFLAG_DECISION_PENDING 0x00000040u /* the volume is not online yet (or the control block is not readable yet): I/O is held, the session is undecided */
#define DMSFZ_VOLFLAG_CONTROL_READ_A_FAILED 0x00000080u /* the last control block attempt could not read slot A; LastError holds the NTSTATUS */
#define DMSFZ_VOLFLAG_CONTROL_READ_B_FAILED 0x00000100u /* ... slot B */
#define DMSFZ_VOLFLAG_CONTROL_COMMIT_FAILED 0x00000200u
/* Overlay I/O chain, one flag per step that has failed at least once this session; LastError holds the NTSTATUS of the FIRST failure (steps: DMSFZ_STEP_* in DmsFreezeFlt.h). */
#define DMSFZ_VOLFLAG_IO_ENCRYPT_FAILED 0x00000400u      /* BCryptEncrypt (or its self-test at overlay creation) */
#define DMSFZ_VOLFLAG_IO_DECRYPT_FAILED 0x00000800u      /* BCryptDecrypt */
#define DMSFZ_VOLFLAG_IO_RAW_WRITE_FAILED 0x00001000u    /* write of the overlay medium on the device below */
#define DMSFZ_VOLFLAG_IO_RAW_READ_FAILED 0x00002000u     /* read of the overlay medium */
#define DMSFZ_VOLFLAG_IO_RAW_FLUSH_FAILED 0x00004000u    /* flush of the device below */
#define DMSFZ_VOLFLAG_IO_PARAMETER_REFUSED 0x00008000u   /* the encrypting backend refused a request (alignment, size) */
#define DMSFZ_VOLFLAG_IO_ENGINE_WRITE_FAILED 0x00010000u /* the engine failed a write (slot allocation, overlay full, ...) */
#define DMSFZ_VOLFLAG_CRYPTO_OWN_XTS 0x00040000u         /* the overlay cipher is the driver's own XTS over CNG AES-ECB (dispatch level): CNG's XTS-AES did not work at dispatch level; LastError holds the NTSTATUS of that first failure */
#define DMSFZ_VOLFLAG_CRYPTO_PASSIVE_MODE 0x00020000u    /* the overlay cipher runs in the ordinary (pageable) CNG mode: the dispatch-level mode did not work (never on a system volume) */ /* the boot-time commit (generation + 1) failed; LastError holds the NTSTATUS */

/* DMSFZ_VOLUME_STATUS.SessionMode */
#define DMSFZ_VOLSESSION_NOT_CONFIGURED 0u
#define DMSFZ_VOLSESSION_FROZEN 1u
#define DMSFZ_VOLSESSION_THAWED 2u
#define DMSFZ_VOLSESSION_THAWED_COUNTING 3u           /* thawed because the control block said "thawed for N restarts" */

/* DMSFZ_VOLUME_STATUS.ControlStatus */
#define DMSFZ_CONTROL_OK 0u
#define DMSFZ_CONTROL_FAILSAFE_DEFAULT 1u
#define DMSFZ_CONTROL_READ_ERROR 2u
#define DMSFZ_CONTROL_NO_LAYOUT 3u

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
    /* Protocol 3, appended at fixed offsets (the fields above keep theirs). */
    unsigned long OverlayType;                   /* 464: DMSFZ_OVERLAY_TYPE_* */
    unsigned long Flags;                         /* 468: DMSFZ_VOLFLAG_* */
    unsigned long SessionMode;                   /* 472: DMSFZ_SESSION_* */
    unsigned long NextMode;                      /* 476: the control block's mode now (1 frozen, 2 thawed, 3 thawed for N restarts), 0 if none */
    unsigned long ThawRestartsRemaining;         /* 480 */
    unsigned long ControlStatus;                 /* 484: DMSFZ_CONTROL_* */
    unsigned long long Generation;               /* 488: boot generation of this session (control block) */
    unsigned long long PassThroughBytes;         /* 496: total length of the layout's extents */
    unsigned long long PassThroughWrites;        /* 504: write requests that went to the device inside extents this session */
} DMSFZ_VOLUME_STATUS;

typedef struct _DMSFZ_VOLUME_LIST {
    unsigned long StructSize;                    /* sizeof(DMSFZ_VOLUME_LIST) */
    unsigned long Count;                         /* entries filled in Volumes */
    DMSFZ_VOLUME_STATUS Volumes[DMSFZ_MAX_VOLUMES];
} DMSFZ_VOLUME_LIST;

/* Input of IOCTL_DMSFZ_SET_NEXT_STATE. Output: the volume's DMSFZ_VOLUME_STATUS, read back after the commit. */
typedef struct _DMSFZ_SET_NEXT_STATE {
    unsigned long StructSize;                    /* sizeof(DMSFZ_SET_NEXT_STATE) = 416 */
    unsigned long Mode;                          /* 1 frozen, 2 thawed, 3 thawed for ThawRestarts restarts */
    unsigned long ThawRestarts;                  /* 1 to 50 for mode 3, otherwise 0 */
    unsigned long Flags;                         /* control block flags (the storage engine's DMSFZ_CTL_FLAG_*), stored verbatim */
    wchar_t InstanceId[DMSFZ_INSTANCE_ID_CHARS]; /* the volume's device instance id */
} DMSFZ_SET_NEXT_STATE;

#define DMSFZ_MAX_THAW_RESTARTS 50

#endif /* DMS_FREEZE_FLT_IOCTL_H */
