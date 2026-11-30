/*
 * DMS Freeze volume filter, Phase 5 (copy-on-write on secondary volumes).
 *
 * A WDM upper filter for volume device objects. An unconfigured volume passes every request down unchanged. A configured volume is
 * frozen while it runs: every write goes into a RAM overlay, reads return the overlay view, and the overlay is discarded when the volume
 * stops, so the volume comes back unchanged at every restart. The design and the reasons for every rule below are in
 * freeze/docs/DRIVER_DESIGN.md (sections 4 to 8, 12 and 14a).
 *
 * Configuration: HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\Volumes holds one REG_DWORD per protected volume.
 * The value name is the volume's device instance id, the data is the overlay size in MiB. It is read when the volume starts. Removing
 * the value thaws the volume from its next start. The system volume is not protected by this phase, so the registry is durable.
 */
#ifndef DMS_FREEZE_FLT_H
#define DMS_FREEZE_FLT_H

#include <ntddk.h>
#include <wdmsec.h>

#include "../include/DmsFreezeFltIoctl.h"
#include "../../storage-engine/include/dmsfz_engine.h"

#define DMSFZ_POOL_TAG 'zFmD'
#define DMSFZ_DRIVER_VERSION L"0.2.0-phase5"

#define DMSFZ_CONTROL_DEVICE_NAME L"\\Device\\DmsFreezeFltCtl"
#define DMSFZ_CONTROL_LINK_NAME L"\\DosDevices\\Global\\DmsFreezeFlt"

/* Only SYSTEM and the Administrators group may open the control device (DRIVER_DESIGN.md section 6). */
#define DMSFZ_CONTROL_SDDL L"D:P(A;;GA;;;SY)(A;;GA;;;BA)"

/* Accepted overlay sizes; a configured value outside the range is clamped. */
#define DMSFZ_MIN_OVERLAY_MB 16u
#define DMSFZ_MAX_OVERLAY_MB 16384u

typedef enum _DMSFZ_DEVICE_KIND {
    DmsfzFilterDevice = 1,
    DmsfzControlDevice = 2,
} DMSFZ_DEVICE_KIND;

/* Every device extension starts with the kind, so a dispatch routine can tell the two device objects apart. */
typedef struct _DMSFZ_COMMON_EXTENSION {
    DMSFZ_DEVICE_KIND Kind;
} DMSFZ_COMMON_EXTENSION;

typedef struct _DMSFZ_PROTECTION DMSFZ_PROTECTION, *PDMSFZ_PROTECTION;

typedef struct _DMSFZ_FILTER_EXTENSION {
    DMSFZ_COMMON_EXTENSION Common;
    PDEVICE_OBJECT Self;
    PDEVICE_OBJECT LowerDevice;
    PDEVICE_OBJECT PhysicalDevice;
    IO_REMOVE_LOCK RemoveLock;
    LIST_ENTRY Link;                              /* in the list of filtered volumes, under the control lock */
    PDMSFZ_PROTECTION Protection;                 /* set while this volume is frozen in this session, NULL otherwise */
    ULONG ProtectionState;                        /* DMSFZ_VOLUME_* */
    NTSTATUS ProtectionError;
    WCHAR InstanceId[DMSFZ_INSTANCE_ID_CHARS];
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
_Dispatch_type_(IRP_MJ_READ) _Dispatch_type_(IRP_MJ_WRITE) _Dispatch_type_(IRP_MJ_FLUSH_BUFFERS) DRIVER_DISPATCH DmsfzDispatchReadWrite;
DRIVER_DISPATCH DmsfzDispatchPassThrough;

IO_COMPLETION_ROUTINE DmsfzUsageNotificationCompletion;

/* DmsFreezeFltPlatform.c */
VOID DmsfzKernelPlatformInit(_Out_ dmsfz_platform *platform);

/* DmsFreezeFltProtect.c. All but DmsfzProtectionQueue and DmsfzProtectionFilterIoctl run at PASSIVE_LEVEL. */
NTSTATUS DmsfzProtectionInitialize(_In_ PUNICODE_STRING registryPath);
VOID DmsfzProtectionCleanup(VOID);
VOID DmsfzProtectionStart(_Inout_ PDMSFZ_FILTER_EXTENSION extension);
VOID DmsfzProtectionStop(_Inout_ PDMSFZ_FILTER_EXTENSION extension);
NTSTATUS DmsfzProtectionQueue(_In_ PDMSFZ_FILTER_EXTENSION extension, _Inout_ PIRP irp);
BOOLEAN DmsfzProtectionFilterIoctl(_In_ PDMSFZ_FILTER_EXTENSION extension, _Inout_ PIRP irp, _Out_ NTSTATUS *status);
VOID DmsfzProtectionFillStatus(_In_ PDMSFZ_FILTER_EXTENSION extension, _Out_ DMSFZ_VOLUME_STATUS *status);

#endif /* DMS_FREEZE_FLT_H */
