/*
 * DMS Freeze volume filter. See DmsFreezeFlt.h and freeze/docs/DRIVER_DESIGN.md.
 *
 * Rules this file keeps (DRIVER_DESIGN.md sections 5 to 7 and 12):
 * - Fail open: a volume the filter cannot attach to keeps working unfiltered, and DriverEntry and AddDevice never fail a volume.
 * - Never attach in Safe Mode (decision OQ-D2), so Safe Mode stays a recovery path.
 * - An unconfigured volume sees every request go down unchanged. A frozen volume's reads, writes and flushes go to its worker
 *   (DmsFreezeFltProtect.c); everything else still goes down, except the device controls that could change the base volume.
 * - The dispatch paths are non-paged and allocation-free, because they can run in the paging path at APC_LEVEL.
 * - Documented attachment and DDIs only: no hooking, no hiding, no undocumented structures.
 */
#include "DmsFreezeFlt.h"

#include <ntstrsafe.h>

/* Exported by the kernel and documented for this purpose ("Determining Whether the Operating System Is Running in Safe Mode"). */
extern PULONG InitSafeBootMode;

/* The user-mode side (scripts\DmsFreezeFltTestVm.ps1 and the engine's driver client) parses the structures at these offsets. */
C_ASSERT(sizeof(DMSFZ_DRIVER_STATUS) == 112);
C_ASSERT(FIELD_OFFSET(DMSFZ_DRIVER_STATUS, AttachFailures) == 16);
C_ASSERT(FIELD_OFFSET(DMSFZ_DRIVER_STATUS, ReadsPassed) == 24);
C_ASSERT(FIELD_OFFSET(DMSFZ_DRIVER_STATUS, OtherRequestsPassed) == 40);
C_ASSERT(FIELD_OFFSET(DMSFZ_DRIVER_STATUS, DriverVersion) == 48);
C_ASSERT(sizeof(DMSFZ_VOLUME_STATUS) == 512);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, State) == 400);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, Level) == 404);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, LastError) == 408);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, SectorSize) == 412);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, VolumeBytes) == 416);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, OverlayMaxBytes) == 424);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, OverlayUsedBytes) == 432);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, WritesRedirected) == 440);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, WritesFailed) == 448);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, ReadsServed) == 456);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, OverlayType) == 464);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, Flags) == 468);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, SessionMode) == 472);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, NextMode) == 476);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, ThawRestartsRemaining) == 480);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, ControlStatus) == 484);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, Generation) == 488);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, PassThroughBytes) == 496);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_STATUS, PassThroughWrites) == 504);
C_ASSERT(FIELD_OFFSET(DMSFZ_VOLUME_LIST, Volumes) == 8);
C_ASSERT(sizeof(DMSFZ_VOLUME_LIST) == 8 + DMSFZ_MAX_VOLUMES * 512);
C_ASSERT(sizeof(DMSFZ_VOLUME_LIST) == 8200);
C_ASSERT(sizeof(DMSFZ_SET_NEXT_STATE) == 416);
C_ASSERT(FIELD_OFFSET(DMSFZ_SET_NEXT_STATE, Mode) == 4);
C_ASSERT(FIELD_OFFSET(DMSFZ_SET_NEXT_STATE, ThawRestarts) == 8);
C_ASSERT(FIELD_OFFSET(DMSFZ_SET_NEXT_STATE, Flags) == 12);
C_ASSERT(FIELD_OFFSET(DMSFZ_SET_NEXT_STATE, InstanceId) == 16);
C_ASSERT((ULONG)IOCTL_DMSFZ_GET_STATUS == 0x8F5A6000u);
C_ASSERT((ULONG)IOCTL_DMSFZ_GET_VOLUMES == 0x8F5A6004u);
C_ASSERT((ULONG)IOCTL_DMSFZ_SET_NEXT_STATE == 0x8F5AA040u);

/* Device interface class of the control device (IoCreateDeviceSecure needs one). */
static const GUID DmsfzControlClassGuid = { 0xab708335, 0x8b5d, 0x4c36, { 0x86, 0xec, 0xe7, 0x9e, 0x8e, 0x16, 0x5f, 0x6d } };

/*
 * The control lock guards the control device and the list of filtered volumes. The control device exists while at least one volume
 * is filtered, so that it never keeps the driver from unloading.
 */
static FAST_MUTEX DmsfzControlLock;
static PDEVICE_OBJECT DmsfzControl;
static LIST_ENTRY DmsfzVolumes;

static volatile LONG DmsfzAttachedVolumes;
static volatile LONG DmsfzAttachFailures;
static volatile LONG64 DmsfzReadsPassed;
static volatile LONG64 DmsfzWritesPassed;
static volatile LONG64 DmsfzOtherRequestsPassed;

#ifdef ALLOC_PRAGMA
#pragma alloc_text(INIT, DriverEntry)
#endif

static VOID DmsfzCountPassed(_In_ UCHAR majorFunction)
{
    if (majorFunction == IRP_MJ_READ) {
        InterlockedIncrement64(&DmsfzReadsPassed);
    } else if (majorFunction == IRP_MJ_WRITE) {
        InterlockedIncrement64(&DmsfzWritesPassed);
    } else {
        InterlockedIncrement64(&DmsfzOtherRequestsPassed);
    }
}

static NTSTATUS DmsfzCompleteRequest(_In_ PIRP irp, _In_ NTSTATUS status, _In_ ULONG_PTR information)
{
    irp->IoStatus.Status = status;
    irp->IoStatus.Information = information;
    IoCompleteRequest(irp, IO_NO_INCREMENT);
    return status;
}

static BOOLEAN DmsfzIsControlDevice(_In_ PDEVICE_OBJECT deviceObject)
{
    return ((DMSFZ_COMMON_EXTENSION *)deviceObject->DeviceExtension)->Kind == DmsfzControlDevice;
}

/* Sends a request to the volume below exactly as it arrived. The caller holds the remove lock; it is released here. */
NTSTATUS DmsfzSendDownLocked(_In_ PDMSFZ_FILTER_EXTENSION extension, _In_ PIRP irp)
{
    IoSkipCurrentIrpStackLocation(irp);
    NTSTATUS status = IoCallDriver(extension->LowerDevice, irp);
    IoReleaseRemoveLock(&extension->RemoveLock, irp);
    return status;
}

static NTSTATUS DmsfzForwardLocked(_In_ PDMSFZ_FILTER_EXTENSION extension, _In_ PIRP irp)
{
    DmsfzCountPassed(IoGetCurrentIrpStackLocation(irp)->MajorFunction);
    return DmsfzSendDownLocked(extension, irp);
}

static NTSTATUS DmsfzForward(_In_ PDMSFZ_FILTER_EXTENSION extension, _In_ PIRP irp)
{
    NTSTATUS status = IoAcquireRemoveLock(&extension->RemoveLock, irp);
    if (!NT_SUCCESS(status)) {
        return DmsfzCompleteRequest(irp, status, 0);
    }
    return DmsfzForwardLocked(extension, irp);
}

static NTSTATUS DmsfzCreateControlDevice(_In_ PDRIVER_OBJECT driverObject)
{
    UNICODE_STRING name = RTL_CONSTANT_STRING(DMSFZ_CONTROL_DEVICE_NAME);
    UNICODE_STRING link = RTL_CONSTANT_STRING(DMSFZ_CONTROL_LINK_NAME);
    UNICODE_STRING sddl = RTL_CONSTANT_STRING(DMSFZ_CONTROL_SDDL);
    PDEVICE_OBJECT device = NULL;

    NTSTATUS status = IoCreateDeviceSecure(driverObject, sizeof(DMSFZ_CONTROL_EXTENSION), &name, DMSFZ_DEVICE_TYPE,
        FILE_DEVICE_SECURE_OPEN, FALSE, &sddl, &DmsfzControlClassGuid, &device);
    if (!NT_SUCCESS(status)) {
        return status;
    }

    ((PDMSFZ_CONTROL_EXTENSION)device->DeviceExtension)->Common.Kind = DmsfzControlDevice;

    status = IoCreateSymbolicLink(&link, &name);
    if (!NT_SUCCESS(status)) {
        IoDeleteDevice(device);
        return status;
    }

    device->Flags |= DO_BUFFERED_IO;
    device->Flags &= ~DO_DEVICE_INITIALIZING;
    DmsfzControl = device;
    return STATUS_SUCCESS;
}

/*
 * Creating and deleting the control device needs PASSIVE_LEVEL, which ExAcquireFastMutex would raise to APC_LEVEL. As in
 * Microsoft's filter sample, APCs are disabled with a critical region and the unsafe variants keep the IRQL where it is.
 */
static VOID DmsfzLockControl(VOID)
{
    KeEnterCriticalRegion();
    ExAcquireFastMutexUnsafe(&DmsfzControlLock);
}

static VOID DmsfzUnlockControl(VOID)
{
    ExReleaseFastMutexUnsafe(&DmsfzControlLock);
    KeLeaveCriticalRegion();
}

static VOID DmsfzVolumeAttached(_In_ PDRIVER_OBJECT driverObject, _In_ PDMSFZ_FILTER_EXTENSION extension)
{
    DmsfzLockControl();
    InsertTailList(&DmsfzVolumes, &extension->Link);
    InterlockedIncrement(&DmsfzAttachedVolumes);
    if (DmsfzControl == NULL) {
        /*
         * The control device only reports status. If it cannot be created the volume is still filtered; the next attach tries again.
         * One known case: a handle still open on the previous control device keeps its name, so creation fails until that handle closes.
         */
        (VOID)DmsfzCreateControlDevice(driverObject);
    }
    DmsfzUnlockControl();
}

/* Takes the volume off the list first, so that the status IOCTL can no longer look at its protection while it is torn down. */
static VOID DmsfzVolumeDetached(_In_ PDMSFZ_FILTER_EXTENSION extension)
{
    DmsfzLockControl();
    RemoveEntryList(&extension->Link);
    if (InterlockedDecrement(&DmsfzAttachedVolumes) == 0 && DmsfzControl != NULL) {
        UNICODE_STRING link = RTL_CONSTANT_STRING(DMSFZ_CONTROL_LINK_NAME);
        (VOID)IoDeleteSymbolicLink(&link);
        IoDeleteDevice(DmsfzControl);
        DmsfzControl = NULL;
    }
    DmsfzUnlockControl();
}

NTSTATUS DriverEntry(_In_ PDRIVER_OBJECT DriverObject, _In_ PUNICODE_STRING RegistryPath)
{
    ExInitializeDriverRuntime(DrvRtPoolNxOptIn);
    ExInitializeFastMutex(&DmsfzControlLock);
    InitializeListHead(&DmsfzVolumes);

    /* Without the configuration path no volume is protected; the filter still loads and passes everything through (fail open). */
    (VOID)DmsfzProtectionInitialize(RegistryPath);

    for (ULONG i = 0; i <= IRP_MJ_MAXIMUM_FUNCTION; i++) {
        DriverObject->MajorFunction[i] = DmsfzDispatchPassThrough;
    }
    DriverObject->MajorFunction[IRP_MJ_PNP] = DmsfzDispatchPnp;
    DriverObject->MajorFunction[IRP_MJ_POWER] = DmsfzDispatchPower;
    DriverObject->MajorFunction[IRP_MJ_CREATE] = DmsfzDispatchCreateClose;
    DriverObject->MajorFunction[IRP_MJ_CLOSE] = DmsfzDispatchCreateClose;
    DriverObject->MajorFunction[IRP_MJ_CLEANUP] = DmsfzDispatchCreateClose;
    DriverObject->MajorFunction[IRP_MJ_DEVICE_CONTROL] = DmsfzDispatchDeviceControl;
    DriverObject->MajorFunction[IRP_MJ_READ] = DmsfzDispatchReadWrite;
    DriverObject->MajorFunction[IRP_MJ_WRITE] = DmsfzDispatchReadWrite;
    DriverObject->MajorFunction[IRP_MJ_FLUSH_BUFFERS] = DmsfzDispatchReadWrite;
    DriverObject->DriverExtension->AddDevice = DmsfzAddDevice;
    DriverObject->DriverUnload = DmsfzUnload;

    return STATUS_SUCCESS;
}

VOID DmsfzUnload(_In_ PDRIVER_OBJECT DriverObject)
{
    UNREFERENCED_PARAMETER(DriverObject);

    /* The PnP manager unloads the driver only after every filter device was removed, and the control device went with the last one. */
    NT_ASSERT(DmsfzControl == NULL);
    DmsfzProtectionCleanup();
}

NTSTATUS DmsfzAddDevice(_In_ PDRIVER_OBJECT DriverObject, _In_ PDEVICE_OBJECT PhysicalDeviceObject)
{
    if (*InitSafeBootMode != 0) {
        return STATUS_SUCCESS;
    }

    /* Take the device type from the current top of the stack, as Microsoft's filter sample does. */
    PDEVICE_OBJECT top = IoGetAttachedDeviceReference(PhysicalDeviceObject);
    DEVICE_TYPE deviceType = top->DeviceType;
    ObDereferenceObject(top);

    PDEVICE_OBJECT filter = NULL;
    /* Not a leak: once attached, the device object belongs to the volume's device stack and IRP_MN_REMOVE_DEVICE deletes it. */
#pragma warning(push)
#pragma warning(disable: 6014)
    NTSTATUS status = IoCreateDevice(DriverObject, sizeof(DMSFZ_FILTER_EXTENSION), NULL, deviceType, FILE_DEVICE_SECURE_OPEN,
        FALSE, &filter);
#pragma warning(pop)
    if (!NT_SUCCESS(status)) {
        InterlockedIncrement(&DmsfzAttachFailures);
        return STATUS_SUCCESS;
    }

    PDMSFZ_FILTER_EXTENSION extension = (PDMSFZ_FILTER_EXTENSION)filter->DeviceExtension;
    RtlZeroMemory(extension, sizeof(*extension));
    extension->Common.Kind = DmsfzFilterDevice;
    extension->Self = filter;
    extension->PhysicalDevice = PhysicalDeviceObject;
    extension->ProtectionState = DMSFZ_VOLUME_PASS_THROUGH;
    IoInitializeRemoveLock(&extension->RemoveLock, DMSFZ_POOL_TAG, 0, 0);

    status = IoAttachDeviceToDeviceStackSafe(filter, PhysicalDeviceObject, &extension->LowerDevice);
    if (!NT_SUCCESS(status)) {
        IoDeleteDevice(filter);
        InterlockedIncrement(&DmsfzAttachFailures);
        return STATUS_SUCCESS;
    }

    /* Look exactly like the device below to whoever attaches above. */
    filter->Flags |= extension->LowerDevice->Flags & (DO_BUFFERED_IO | DO_DIRECT_IO | DO_POWER_PAGABLE);
    filter->DeviceType = extension->LowerDevice->DeviceType;
    filter->Characteristics = extension->LowerDevice->Characteristics;
    filter->AlignmentRequirement = extension->LowerDevice->AlignmentRequirement;

    DmsfzVolumeAttached(DriverObject, extension);

    filter->Flags &= ~DO_DEVICE_INITIALIZING;
    return STATUS_SUCCESS;
}

NTSTATUS DmsfzDispatchPassThrough(_In_ PDEVICE_OBJECT DeviceObject, _Inout_ PIRP Irp)
{
    if (DmsfzIsControlDevice(DeviceObject)) {
        return DmsfzCompleteRequest(Irp, STATUS_INVALID_DEVICE_REQUEST, 0);
    }

    return DmsfzForward((PDMSFZ_FILTER_EXTENSION)DeviceObject->DeviceExtension, Irp);
}

NTSTATUS DmsfzDispatchReadWrite(_In_ PDEVICE_OBJECT DeviceObject, _Inout_ PIRP Irp)
{
    if (DmsfzIsControlDevice(DeviceObject)) {
        return DmsfzCompleteRequest(Irp, STATUS_INVALID_DEVICE_REQUEST, 0);
    }

    PDMSFZ_FILTER_EXTENSION extension = (PDMSFZ_FILTER_EXTENSION)DeviceObject->DeviceExtension;
    NTSTATUS status = IoAcquireRemoveLock(&extension->RemoveLock, Irp);
    if (!NT_SUCCESS(status)) {
        return DmsfzCompleteRequest(Irp, status, 0);
    }

    if (DmsfzProtectionHoldsIo(extension->Protection)) {
        /* Frozen: forwarded when entirely inside a pass-through extent, otherwise the worker answers and releases the remove lock. */
        return DmsfzProtectionDispatch(extension, Irp);
    }
    return DmsfzForwardLocked(extension, Irp);
}

NTSTATUS DmsfzDispatchCreateClose(_In_ PDEVICE_OBJECT DeviceObject, _Inout_ PIRP Irp)
{
    if (DmsfzIsControlDevice(DeviceObject)) {
        return DmsfzCompleteRequest(Irp, STATUS_SUCCESS, 0);
    }

    return DmsfzForward((PDMSFZ_FILTER_EXTENSION)DeviceObject->DeviceExtension, Irp);
}

static NTSTATUS DmsfzGetStatus(_Inout_ PIRP irp, _In_ ULONG outputLength)
{
    if (outputLength < sizeof(DMSFZ_DRIVER_STATUS)) {
        return DmsfzCompleteRequest(irp, STATUS_BUFFER_TOO_SMALL, 0);
    }

    DMSFZ_DRIVER_STATUS *out = (DMSFZ_DRIVER_STATUS *)irp->AssociatedIrp.SystemBuffer;
    RtlZeroMemory(out, sizeof(*out));
    out->StructSize = sizeof(*out);
    out->ProtocolVersion = DMSFZ_PROTOCOL_VERSION;
    out->Capabilities = DMSFZ_CAP_RAM_OVERLAY | DMSFZ_CAP_DISK_OVERLAY | DMSFZ_CAP_SYSTEM_VOLUME | DMSFZ_CAP_PASS_THROUGH_RANGES |
        DMSFZ_CAP_CONTROL_BLOCK | DMSFZ_CAP_OVERLAY_ENCRYPTION;
    out->AttachedVolumes = (ULONG)InterlockedCompareExchange(&DmsfzAttachedVolumes, 0, 0);
    out->AttachFailures = (ULONG)InterlockedCompareExchange(&DmsfzAttachFailures, 0, 0);
    out->ReadsPassed = (ULONG64)InterlockedCompareExchange64(&DmsfzReadsPassed, 0, 0);
    out->WritesPassed = (ULONG64)InterlockedCompareExchange64(&DmsfzWritesPassed, 0, 0);
    out->OtherRequestsPassed = (ULONG64)InterlockedCompareExchange64(&DmsfzOtherRequestsPassed, 0, 0);
    (VOID)RtlStringCchCopyW(out->DriverVersion, DMSFZ_DRIVER_VERSION_CHARS, DMSFZ_DRIVER_VERSION);

    return DmsfzCompleteRequest(irp, STATUS_SUCCESS, sizeof(*out));
}

static NTSTATUS DmsfzGetVolumes(_Inout_ PIRP irp, _In_ ULONG outputLength)
{
    if (outputLength < sizeof(DMSFZ_VOLUME_LIST)) {
        return DmsfzCompleteRequest(irp, STATUS_BUFFER_TOO_SMALL, 0);
    }

    DMSFZ_VOLUME_LIST *out = (DMSFZ_VOLUME_LIST *)irp->AssociatedIrp.SystemBuffer;
    RtlZeroMemory(out, sizeof(*out));
    out->StructSize = sizeof(*out);

    DmsfzLockControl();
    for (PLIST_ENTRY entry = DmsfzVolumes.Flink; entry != &DmsfzVolumes && out->Count < DMSFZ_MAX_VOLUMES; entry = entry->Flink) {
        DmsfzProtectionFillStatus(CONTAINING_RECORD(entry, DMSFZ_FILTER_EXTENSION, Link), &out->Volumes[out->Count]);
        out->Count++;
    }
    DmsfzUnlockControl();

    return DmsfzCompleteRequest(irp, STATUS_SUCCESS, sizeof(*out));
}

/*
 * Commits the next boot's mode in one volume's control block and returns that volume's status read back. The control lock keeps the
 * volume from being removed while its control block is used (a removal takes the volume off the list first), the remove lock keeps the
 * device below alive. Only the control extent of that volume is written.
 */
static NTSTATUS DmsfzSetNextState(_Inout_ PIRP irp, _In_ ULONG inputLength, _In_ ULONG outputLength)
{
    DMSFZ_SET_NEXT_STATE request;

    if (inputLength < sizeof(request) || outputLength < sizeof(DMSFZ_VOLUME_STATUS)) {
        return DmsfzCompleteRequest(irp, inputLength < sizeof(request) ? STATUS_INVALID_PARAMETER : STATUS_BUFFER_TOO_SMALL, 0);
    }
    /* METHOD_BUFFERED: input and output share one buffer, so the request is copied out before the answer is written. */
    RtlCopyMemory(&request, irp->AssociatedIrp.SystemBuffer, sizeof(request));
    if (request.StructSize != sizeof(request) || request.Mode < DMSFZ_CTL_MODE_FROZEN || request.Mode > DMSFZ_CTL_MODE_THAWED_RESTARTS ||
        (request.Mode == DMSFZ_CTL_MODE_THAWED_RESTARTS && (request.ThawRestarts < 1 || request.ThawRestarts > DMSFZ_MAX_THAW_RESTARTS)) ||
        (request.Mode != DMSFZ_CTL_MODE_THAWED_RESTARTS && request.ThawRestarts != 0)) {
        return DmsfzCompleteRequest(irp, STATUS_INVALID_PARAMETER, 0);
    }
    request.InstanceId[DMSFZ_INSTANCE_ID_CHARS - 1] = L'\0';
    if (request.InstanceId[0] == L'\0') {
        return DmsfzCompleteRequest(irp, STATUS_INVALID_PARAMETER, 0);
    }

    UNICODE_STRING wanted;
    RtlInitUnicodeString(&wanted, request.InstanceId);
    NTSTATUS status = STATUS_NOT_FOUND;
    DmsfzLockControl();
    for (PLIST_ENTRY entry = DmsfzVolumes.Flink; entry != &DmsfzVolumes; entry = entry->Flink) {
        PDMSFZ_FILTER_EXTENSION extension = CONTAINING_RECORD(entry, DMSFZ_FILTER_EXTENSION, Link);
        UNICODE_STRING candidate;
        RtlInitUnicodeString(&candidate, extension->InstanceId);
        if (!RtlEqualUnicodeString(&wanted, &candidate, TRUE)) {
            continue;
        }
        status = IoAcquireRemoveLock(&extension->RemoveLock, irp);
        if (NT_SUCCESS(status)) {
            status = DmsfzProtectionSetNextState(extension, request.Mode, request.ThawRestarts, request.Flags);
            if (NT_SUCCESS(status)) {
                DMSFZ_VOLUME_STATUS *out = (DMSFZ_VOLUME_STATUS *)irp->AssociatedIrp.SystemBuffer;
                DmsfzProtectionFillStatus(extension, out);
            }
            IoReleaseRemoveLock(&extension->RemoveLock, irp);
        }
        break;
    }
    DmsfzUnlockControl();

    return DmsfzCompleteRequest(irp, status, NT_SUCCESS(status) ? sizeof(DMSFZ_VOLUME_STATUS) : 0);
}

static NTSTATUS DmsfzControlDeviceControl(_Inout_ PIRP irp)
{
    PIO_STACK_LOCATION stack = IoGetCurrentIrpStackLocation(irp);
    ULONG outputLength = stack->Parameters.DeviceIoControl.OutputBufferLength;

    switch (stack->Parameters.DeviceIoControl.IoControlCode) {
    case IOCTL_DMSFZ_GET_STATUS:
        return DmsfzGetStatus(irp, outputLength);
    case IOCTL_DMSFZ_GET_VOLUMES:
        return DmsfzGetVolumes(irp, outputLength);
    case IOCTL_DMSFZ_SET_NEXT_STATE:
        return DmsfzSetNextState(irp, stack->Parameters.DeviceIoControl.InputBufferLength, outputLength);
    default:
        return DmsfzCompleteRequest(irp, STATUS_INVALID_DEVICE_REQUEST, 0);
    }
}

NTSTATUS DmsfzDispatchDeviceControl(_In_ PDEVICE_OBJECT DeviceObject, _Inout_ PIRP Irp)
{
    if (DmsfzIsControlDevice(DeviceObject)) {
        return DmsfzControlDeviceControl(Irp);
    }

    PDMSFZ_FILTER_EXTENSION extension = (PDMSFZ_FILTER_EXTENSION)DeviceObject->DeviceExtension;
    NTSTATUS status = IoAcquireRemoveLock(&extension->RemoveLock, Irp);
    if (!NT_SUCCESS(status)) {
        return DmsfzCompleteRequest(Irp, status, 0);
    }

    if (DmsfzProtectionHoldsIo(extension->Protection)) {
        DMSFZ_IOCTL_ACTION action = DmsfzProtectionFilterIoctl(extension, Irp, &status);
        if (action == DmsfzIoctlCompleted) {
            IoReleaseRemoveLock(&extension->RemoveLock, Irp);
            return status;
        }
        if (action == DmsfzIoctlQueued) {
            /* The worker completes it and releases the remove lock. */
            return STATUS_PENDING;
        }
    }
    return DmsfzForwardLocked(extension, Irp);
}

NTSTATUS DmsfzDispatchPower(_In_ PDEVICE_OBJECT DeviceObject, _Inout_ PIRP Irp)
{
    if (DmsfzIsControlDevice(DeviceObject)) {
        PoStartNextPowerIrp(Irp);
        return DmsfzCompleteRequest(Irp, STATUS_INVALID_DEVICE_REQUEST, 0);
    }

    PDMSFZ_FILTER_EXTENSION extension = (PDMSFZ_FILTER_EXTENSION)DeviceObject->DeviceExtension;

    /* A no-op from Windows Vista on; kept so the pattern matches the documented one for filters. */
    PoStartNextPowerIrp(Irp);

    NTSTATUS status = IoAcquireRemoveLock(&extension->RemoveLock, Irp);
    if (!NT_SUCCESS(status)) {
        return DmsfzCompleteRequest(Irp, status, 0);
    }

    InterlockedIncrement64(&DmsfzOtherRequestsPassed);
    IoSkipCurrentIrpStackLocation(Irp);
    status = PoCallDriver(extension->LowerDevice, Irp);
    IoReleaseRemoveLock(&extension->RemoveLock, Irp);
    return status;
}

NTSTATUS DmsfzUsageNotificationCompletion(_In_ PDEVICE_OBJECT DeviceObject, _In_ PIRP Irp, _In_reads_opt_(_Inexpressible_("varies")) PVOID Context)
{
    PDMSFZ_FILTER_EXTENSION extension = (PDMSFZ_FILTER_EXTENSION)Context;
    /* DmsfzDispatchPnp always passes the filter extension as the context. */
    _Analysis_assume_(extension != NULL);

    if (Irp->PendingReturned) {
        IoMarkIrpPending(Irp);
    }

    /* On the way up a paging, hibernation or dump file may have gone: mimic the driver below (Microsoft's filter sample). */
    if (!(extension->LowerDevice->Flags & DO_POWER_PAGABLE)) {
        DeviceObject->Flags &= ~DO_POWER_PAGABLE;
    }

    IoReleaseRemoveLock(&extension->RemoveLock, Irp);
    return STATUS_CONTINUE_COMPLETION;
}

NTSTATUS DmsfzDispatchPnp(_In_ PDEVICE_OBJECT DeviceObject, _Inout_ PIRP Irp)
{
    if (DmsfzIsControlDevice(DeviceObject)) {
        return DmsfzCompleteRequest(Irp, STATUS_INVALID_DEVICE_REQUEST, 0);
    }

    PDMSFZ_FILTER_EXTENSION extension = (PDMSFZ_FILTER_EXTENSION)DeviceObject->DeviceExtension;
    NTSTATUS status = IoAcquireRemoveLock(&extension->RemoveLock, Irp);
    if (!NT_SUCCESS(status)) {
        return DmsfzCompleteRequest(Irp, status, 0);
    }

    InterlockedIncrement64(&DmsfzOtherRequestsPassed);

    switch (IoGetCurrentIrpStackLocation(Irp)->MinorFunction) {
    case IRP_MN_START_DEVICE:
        /* The volume below starts first; the filter needs no resources of its own. */
        status = IoForwardIrpSynchronously(extension->LowerDevice, Irp) ? Irp->IoStatus.Status : STATUS_UNSUCCESSFUL;
        if (NT_SUCCESS(status)) {
            if (extension->LowerDevice->Characteristics & FILE_REMOVABLE_MEDIA) {
                DeviceObject->Characteristics |= FILE_REMOVABLE_MEDIA;
            }
            /* Freeze the volume now if it is configured, before a file system mounts on it. */
            DmsfzProtectionStart(extension);
        }
        Irp->IoStatus.Status = status;
        IoCompleteRequest(Irp, IO_NO_INCREMENT);
        IoReleaseRemoveLock(&extension->RemoveLock, Irp);
        return status;

    case IRP_MN_QUERY_REMOVE_DEVICE:
    case IRP_MN_QUERY_STOP_DEVICE:
        if (extension->Protection != NULL) {
            /* Stopping a frozen volume would silently discard its overlay while the system still uses it. Restart instead. */
            status = DmsfzCompleteRequest(Irp, STATUS_DEVICE_BUSY, 0);
            IoReleaseRemoveLock(&extension->RemoveLock, Irp);
            return status;
        }
        return DmsfzSendDownLocked(extension, Irp);

    case IRP_MN_REMOVE_DEVICE:
        /* Wait for every request this filter is still handling, drop the overlay, then leave the stack. */
        IoReleaseRemoveLockAndWait(&extension->RemoveLock, Irp);
        DmsfzVolumeDetached(extension);
        DmsfzProtectionStop(extension);
        IoSkipCurrentIrpStackLocation(Irp);
        status = IoCallDriver(extension->LowerDevice, Irp);
        IoDetachDevice(extension->LowerDevice);
        IoDeleteDevice(DeviceObject);
        return status;

    case IRP_MN_DEVICE_USAGE_NOTIFICATION:
        if (DmsfzProtectionHoldsIo(extension->Protection) && IoGetCurrentIrpStackLocation(Irp)->Parameters.UsageNotification.InPath) {
            /*
             * No paging, hibernation or crash-dump file on a frozen volume: paging writes would wait behind the worker that needs
             * memory, and the dump and hibernation paths write the disk directly, outside the overlay (DRIVER_DESIGN.md section 8.3).
             */
            status = DmsfzCompleteRequest(Irp, STATUS_NOT_SUPPORTED, 0);
            IoReleaseRemoveLock(&extension->RemoveLock, Irp);
            return status;
        }
        /* On the way down mimic the driver above; with nobody above, become pageable (Microsoft's filter sample). */
        if (DeviceObject->AttachedDevice == NULL || (DeviceObject->AttachedDevice->Flags & DO_POWER_PAGABLE)) {
            DeviceObject->Flags |= DO_POWER_PAGABLE;
        }
        IoCopyCurrentIrpStackLocationToNext(Irp);
        IoSetCompletionRoutine(Irp, DmsfzUsageNotificationCompletion, extension, TRUE, TRUE, TRUE);
        /* The completion routine releases the remove lock. */
        return IoCallDriver(extension->LowerDevice, Irp);

    default:
        return DmsfzSendDownLocked(extension, Irp);
    }
}
