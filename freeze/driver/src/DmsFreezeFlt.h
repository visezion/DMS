/*
 * DMS Freeze volume filter, Phase 4 (pass-through prototype).
 *
 * A WDM upper filter for volume device objects. In this phase it attaches, passes every request down unchanged, counts what it
 * passed, and detaches cleanly. It never redirects, changes or originates a write, so it protects nothing. The design and the
 * reasons for every rule below are in freeze/docs/DRIVER_DESIGN.md (sections 4 to 7 and 12).
 */
#ifndef DMS_FREEZE_FLT_H
#define DMS_FREEZE_FLT_H

#include <ntddk.h>
#include <wdmsec.h>

#include "../include/DmsFreezeFltIoctl.h"

#define DMSFZ_POOL_TAG 'zFmD'
#define DMSFZ_DRIVER_VERSION L"0.1.0-phase4"

#define DMSFZ_CONTROL_DEVICE_NAME L"\\Device\\DmsFreezeFltCtl"
#define DMSFZ_CONTROL_LINK_NAME L"\\DosDevices\\Global\\DmsFreezeFlt"

/* Only SYSTEM and the Administrators group may open the control device (DRIVER_DESIGN.md section 6). */
#define DMSFZ_CONTROL_SDDL L"D:P(A;;GA;;;SY)(A;;GA;;;BA)"

typedef enum _DMSFZ_DEVICE_KIND {
    DmsfzFilterDevice = 1,
    DmsfzControlDevice = 2,
} DMSFZ_DEVICE_KIND;

/* Every device extension starts with the kind, so a dispatch routine can tell the two device objects apart. */
typedef struct _DMSFZ_COMMON_EXTENSION {
    DMSFZ_DEVICE_KIND Kind;
} DMSFZ_COMMON_EXTENSION;

typedef struct _DMSFZ_FILTER_EXTENSION {
    DMSFZ_COMMON_EXTENSION Common;
    PDEVICE_OBJECT Self;
    PDEVICE_OBJECT LowerDevice;
    PDEVICE_OBJECT PhysicalDevice;
    IO_REMOVE_LOCK RemoveLock;
} DMSFZ_FILTER_EXTENSION, *PDMSFZ_FILTER_EXTENSION;

typedef struct _DMSFZ_CONTROL_EXTENSION {
    DMSFZ_COMMON_EXTENSION Common;
} DMSFZ_CONTROL_EXTENSION, *PDMSFZ_CONTROL_EXTENSION;

DRIVER_INITIALIZE DriverEntry;
DRIVER_UNLOAD DmsfzUnload;
DRIVER_ADD_DEVICE DmsfzAddDevice;

_Dispatch_type_(IRP_MJ_PNP) DRIVER_DISPATCH DmsfzDispatchPnp;
_Dispatch_type_(IRP_MJ_POWER) DRIVER_DISPATCH DmsfzDispatchPower;
_Dispatch_type_(IRP_MJ_CREATE) _Dispatch_type_(IRP_MJ_CLOSE) _Dispatch_type_(IRP_MJ_CLEANUP) DRIVER_DISPATCH DmsfzDispatchCreateClose;
_Dispatch_type_(IRP_MJ_DEVICE_CONTROL) DRIVER_DISPATCH DmsfzDispatchDeviceControl;
DRIVER_DISPATCH DmsfzDispatchPassThrough;

IO_COMPLETION_ROUTINE DmsfzUsageNotificationCompletion;

#endif /* DMS_FREEZE_FLT_H */
