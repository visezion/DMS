/*
 * DMS Freeze volume filter: the control interface, shared by the driver and user mode.
 *
 * The control device is \\.\DmsFreezeFlt (kernel name \Device\DmsFreezeFltCtl). Only SYSTEM and Administrators can open it
 * (DRIVER_DESIGN.md section 6). Every IOCTL is METHOD_BUFFERED. No IOCTL reads or writes volume data or kernel memory.
 */
#ifndef DMS_FREEZE_FLT_IOCTL_H
#define DMS_FREEZE_FLT_IOCTL_H

#define DMSFZ_CONTROL_DEVICE_USER_NAME L"\\\\.\\DmsFreezeFlt"

/* A device type in the range Microsoft reserves for vendors (0x8000 to 0xFFFF). */
#define DMSFZ_DEVICE_TYPE 0x8F5A

/* Raised when the layout of DMSFZ_DRIVER_STATUS or the meaning of an IOCTL changes. */
#define DMSFZ_PROTOCOL_VERSION 1

/* This build only passes I/O through. It never redirects a write, so it never protects anything. */
#define DMSFZ_CAP_PASS_THROUGH_ONLY 0x00000001u

#define IOCTL_DMSFZ_GET_STATUS CTL_CODE(DMSFZ_DEVICE_TYPE, 0x800, METHOD_BUFFERED, FILE_READ_ACCESS)

#define DMSFZ_DRIVER_VERSION_CHARS 32

typedef struct _DMSFZ_DRIVER_STATUS {
    unsigned long StructSize;                         /* sizeof(DMSFZ_DRIVER_STATUS) */
    unsigned long ProtocolVersion;                    /* DMSFZ_PROTOCOL_VERSION */
    unsigned long Capabilities;                       /* DMSFZ_CAP_* */
    unsigned long AttachedVolumes;                    /* filter device objects currently in a volume stack */
    unsigned long AttachFailures;                     /* volumes left unfiltered because creating or attaching failed (fail open) */
    unsigned long long ReadsPassed;                   /* IRP_MJ_READ sent down unchanged, since the driver loaded */
    unsigned long long WritesPassed;                  /* IRP_MJ_WRITE sent down unchanged */
    unsigned long long OtherRequestsPassed;           /* every other request sent down unchanged */
    wchar_t DriverVersion[DMSFZ_DRIVER_VERSION_CHARS]; /* NUL-terminated, for example L"0.1.0-phase4" */
} DMSFZ_DRIVER_STATUS;

#endif /* DMS_FREEZE_FLT_IOCTL_H */
