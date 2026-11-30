/*
 * DMS Freeze volume filter: protection of a configured volume (Phase 5). See DmsFreezeFlt.h and freeze/docs/DRIVER_DESIGN.md.
 *
 * When a configured volume starts, a storage engine with a RAM overlay is created for it and a worker thread is started. From then on
 * its reads, writes and flushes are queued to that thread, which runs the engine at PASSIVE_LEVEL: writes go into the overlay, reads
 * return the overlay view, and the base volume is only ever read. Nothing is written to the base volume, so stopping the volume (or
 * restarting the machine) discards every change. Rules kept here:
 * - fail open: if the overlay cannot be set up the volume passes through and the failure is reported (state and NTSTATUS);
 * - an overlay that is full fails writes with STATUS_DISK_FULL and never writes the base volume;
 * - requests that could change the base volume outside reads and writes (TRIM, pass-through, layout changes) are refused or absorbed.
 */
#include "DmsFreezeFlt.h"

#include <ntddstor.h>
#include <ntdddisk.h>
#include <ntddscsi.h>
#include <ntstrsafe.h>

/* Defines (rather than declares) DEVPKEY_Device_InstanceId in this file only. The storage headers above must come first. */
#include <initguid.h>
#include <devpkey.h>

/* Documented and exported; declared in ntifs.h, which cannot be included together with ntddk.h. */
NTSYSAPI NTSTATUS NTAPI ZwWaitForSingleObject(_In_ HANDLE Handle, _In_ BOOLEAN Alertable, _In_opt_ PLARGE_INTEGER Timeout);

#define DMSFZ_PROTECTION_TAG 'pZFD'
#define DMSFZ_BASE_READ_CHUNK (1024u * 1024u)

struct _DMSFZ_PROTECTION {
    dmsfz_engine *Engine;
    PDMSFZ_FILTER_EXTENSION Extension;
    KSPIN_LOCK QueueLock;
    LIST_ENTRY Queue;
    KEVENT QueueEvent;
    volatile LONG Stop;
    PKTHREAD Worker;
    ULONG64 VolumeBytes;
    ULONG SectorSize;
    volatile LONG64 WritesRedirected;
    volatile LONG64 WritesFailed;
    volatile LONG64 ReadsServed;
};

static UNICODE_STRING DmsfzVolumesKeyPath;

NTSTATUS DmsfzProtectionInitialize(_In_ PUNICODE_STRING registryPath)
{
    static const WCHAR suffix[] = L"\\Parameters\\Volumes";
    USHORT length = (USHORT)(registryPath->Length + sizeof(suffix));

    DmsfzVolumesKeyPath.Buffer = (PWCH)ExAllocatePool2(POOL_FLAG_PAGED, length, DMSFZ_PROTECTION_TAG);
    if (DmsfzVolumesKeyPath.Buffer == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    DmsfzVolumesKeyPath.Length = 0;
    DmsfzVolumesKeyPath.MaximumLength = length;
    (VOID)RtlAppendUnicodeStringToString(&DmsfzVolumesKeyPath, registryPath);
    (VOID)RtlAppendUnicodeToString(&DmsfzVolumesKeyPath, suffix);
    return STATUS_SUCCESS;
}

VOID DmsfzProtectionCleanup(VOID)
{
    if (DmsfzVolumesKeyPath.Buffer != NULL) {
        ExFreePoolWithTag(DmsfzVolumesKeyPath.Buffer, DMSFZ_PROTECTION_TAG);
        DmsfzVolumesKeyPath.Buffer = NULL;
    }
}

/*
 * The configured overlay size in MiB for this volume: STATUS_SUCCESS with 0 when the volume is not configured, STATUS_SUCCESS with
 * the size when it is, and a failure when it is configured but the value cannot be used, so that a configured volume is never
 * silently left unprotected.
 */
static NTSTATUS DmsfzConfiguredOverlayMb(_In_ PCWSTR instanceId, _Out_ ULONG *megabytes)
{
    *megabytes = 0;
    if (DmsfzVolumesKeyPath.Buffer == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }

    OBJECT_ATTRIBUTES attributes;
    InitializeObjectAttributes(&attributes, &DmsfzVolumesKeyPath, OBJ_KERNEL_HANDLE | OBJ_CASE_INSENSITIVE, NULL, NULL);
    HANDLE key = NULL;
    NTSTATUS status = ZwOpenKey(&key, KEY_QUERY_VALUE, &attributes);
    if (status == STATUS_OBJECT_NAME_NOT_FOUND) {
        return STATUS_SUCCESS;
    }
    if (!NT_SUCCESS(status)) {
        return status;
    }

    UNICODE_STRING name;
    RtlInitUnicodeString(&name, instanceId);
    /* KEY_VALUE_PARTIAL_INFORMATION ends with a one-byte Data array; the trailing ULONG gives a REG_DWORD room. */
    struct {
        KEY_VALUE_PARTIAL_INFORMATION Information;
        ULONG Room;
    } query;
    RtlZeroMemory(&query, sizeof(query));
    ULONG returned = 0;
    status = ZwQueryValueKey(key, &name, KeyValuePartialInformation, &query, sizeof(query), &returned);
    ZwClose(key);

    if (status == STATUS_OBJECT_NAME_NOT_FOUND) {
        return STATUS_SUCCESS;
    }
    if (!NT_SUCCESS(status)) {
        /* For example a REG_SZ or a REG_BINARY that does not fit: configured, but not usable. */
        return status;
    }
    if (query.Information.Type != REG_DWORD || query.Information.DataLength != sizeof(ULONG)) {
        return STATUS_INVALID_PARAMETER;
    }
    RtlCopyMemory(megabytes, query.Information.Data, sizeof(*megabytes));
    return STATUS_SUCCESS;
}

/* A quarter of the physical memory, in MiB: the largest RAM overlay a volume may get, whatever is configured. */
static ULONG DmsfzOverlayMemoryCapMb(VOID)
{
    PPHYSICAL_MEMORY_RANGE ranges = MmGetPhysicalMemoryRanges();
    if (ranges == NULL) {
        return DMSFZ_MIN_OVERLAY_MB;
    }

    ULONG64 bytes = 0;
    for (PPHYSICAL_MEMORY_RANGE range = ranges; range->BaseAddress.QuadPart != 0 || range->NumberOfBytes.QuadPart != 0; range++) {
        bytes += (ULONG64)range->NumberOfBytes.QuadPart;
    }
    ExFreePool(ranges);

    ULONG64 capMb = bytes / 4u / (1024u * 1024u);
    return (ULONG)max((ULONG64)DMSFZ_MIN_OVERLAY_MB, min(capMb, (ULONG64)DMSFZ_MAX_OVERLAY_MB));
}

static NTSTATUS DmsfzSyncDeviceControl(_In_ PDEVICE_OBJECT device, _In_ ULONG code, _Out_writes_bytes_(outputLength) PVOID output,
    _In_ ULONG outputLength)
{
    KEVENT event;
    IO_STATUS_BLOCK ioStatus;
    KeInitializeEvent(&event, NotificationEvent, FALSE);

    PIRP irp = IoBuildDeviceIoControlRequest(code, device, NULL, 0, output, outputLength, FALSE, &event, &ioStatus);
    if (irp == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }

    NTSTATUS status = IoCallDriver(device, irp);
    if (status == STATUS_PENDING) {
        (VOID)KeWaitForSingleObject(&event, Executive, KernelMode, FALSE, NULL);
        status = ioStatus.Status;
    }
    return status;
}

/* The base volume's only callback: a synchronous read from the device below. There is deliberately no write callback. */
static dmsfz_status DmsfzBaseRead(void *context, uint64_t offset, void *buffer, size_t length)
{
    PDMSFZ_FILTER_EXTENSION extension = (PDMSFZ_FILTER_EXTENSION)context;
    PUCHAR cursor = (PUCHAR)buffer;

    while (length > 0) {
        ULONG chunk = (ULONG)min(length, (size_t)DMSFZ_BASE_READ_CHUNK);
        KEVENT event;
        IO_STATUS_BLOCK ioStatus;
        LARGE_INTEGER position;
        position.QuadPart = (LONGLONG)offset;
        KeInitializeEvent(&event, NotificationEvent, FALSE);

        PIRP irp = IoBuildSynchronousFsdRequest(IRP_MJ_READ, extension->LowerDevice, cursor, chunk, &position, &event, &ioStatus);
        if (irp == NULL) {
            return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
        }
        IoGetNextIrpStackLocation(irp)->Flags |= SL_OVERRIDE_VERIFY_VOLUME;

        NTSTATUS status = IoCallDriver(extension->LowerDevice, irp);
        if (status == STATUS_PENDING) {
            (VOID)KeWaitForSingleObject(&event, Executive, KernelMode, FALSE, NULL);
            status = ioStatus.Status;
        }
        if (!NT_SUCCESS(status) || ioStatus.Information != chunk) {
            return DMSFZ_STATUS_BASE_IO_ERROR;
        }

        cursor += chunk;
        offset += chunk;
        length -= chunk;
    }
    return DMSFZ_STATUS_OK;
}

static NTSTATUS DmsfzStatusFromEngine(_In_ dmsfz_status status)
{
    switch (status) {
    case DMSFZ_STATUS_OK:
        return STATUS_SUCCESS;
    case DMSFZ_STATUS_INVALID_PARAMETER:
    case DMSFZ_STATUS_OUT_OF_RANGE:
        return STATUS_INVALID_PARAMETER;
    case DMSFZ_STATUS_INSUFFICIENT_RESOURCES:
        return STATUS_INSUFFICIENT_RESOURCES;
    case DMSFZ_STATUS_OVERLAY_FULL:
        return STATUS_DISK_FULL;
    case DMSFZ_STATUS_BASE_IO_ERROR:
    case DMSFZ_STATUS_OVERLAY_IO_ERROR:
        return STATUS_IO_DEVICE_ERROR;
    default:
        return STATUS_UNSUCCESSFUL;
    }
}

static VOID DmsfzProcessRequest(_In_ PDMSFZ_PROTECTION protection, _Inout_ PIRP irp)
{
    PIO_STACK_LOCATION stack = IoGetCurrentIrpStackLocation(irp);
    NTSTATUS status;
    ULONG_PTR information = 0;

    if (stack->MajorFunction == IRP_MJ_FLUSH_BUFFERS) {
        /* Nothing was written to the base volume, so only the overlay is flushed and the request ends here. */
        status = DmsfzStatusFromEngine(dmsfz_engine_flush(protection->Engine));
    } else {
        BOOLEAN isRead = stack->MajorFunction == IRP_MJ_READ;
        ULONG length = isRead ? stack->Parameters.Read.Length : stack->Parameters.Write.Length;
        uint64_t offset = (uint64_t)(isRead ? stack->Parameters.Read.ByteOffset.QuadPart : stack->Parameters.Write.ByteOffset.QuadPart);
        PVOID buffer = NULL;

        if (length == 0) {
            status = STATUS_SUCCESS;
        } else if (irp->MdlAddress == NULL) {
            /* Volume stacks use direct I/O; a request without an MDL is not expected here. */
            status = STATUS_INVALID_PARAMETER;
        } else if ((buffer = MmGetSystemAddressForMdlSafe(irp->MdlAddress, HighPagePriority | MdlMappingNoExecute)) == NULL) {
            status = STATUS_INSUFFICIENT_RESOURCES;
        } else {
            dmsfz_status result = isRead ? dmsfz_engine_read(protection->Engine, offset, buffer, length)
                                         : dmsfz_engine_write(protection->Engine, offset, buffer, length);
            status = DmsfzStatusFromEngine(result);
            if (NT_SUCCESS(status)) {
                information = length;
            }
        }

        if (isRead) {
            InterlockedIncrement64(&protection->ReadsServed);
        } else if (NT_SUCCESS(status)) {
            InterlockedIncrement64(&protection->WritesRedirected);
        } else {
            InterlockedIncrement64(&protection->WritesFailed);
        }
    }

    irp->IoStatus.Status = status;
    irp->IoStatus.Information = information;
    IoCompleteRequest(irp, IO_DISK_INCREMENT);
    /* Acquired by the dispatch routine that queued the request. */
    IoReleaseRemoveLock(&protection->Extension->RemoveLock, irp);
}

static KSTART_ROUTINE DmsfzWorker;

static VOID DmsfzWorker(_In_ PVOID context)
{
    PDMSFZ_PROTECTION protection = (PDMSFZ_PROTECTION)context;

    for (;;) {
        (VOID)KeWaitForSingleObject(&protection->QueueEvent, Executive, KernelMode, FALSE, NULL);

        for (;;) {
            KIRQL oldIrql;
            PLIST_ENTRY entry = NULL;
            KeAcquireSpinLock(&protection->QueueLock, &oldIrql);
            if (!IsListEmpty(&protection->Queue)) {
                entry = RemoveHeadList(&protection->Queue);
            }
            KeReleaseSpinLock(&protection->QueueLock, oldIrql);
            if (entry == NULL) {
                break;
            }
            DmsfzProcessRequest(protection, CONTAINING_RECORD(entry, IRP, Tail.Overlay.ListEntry));
        }

        /* Stop is set only after the remove lock drained every queued request, so the queue is empty now. */
        if (InterlockedCompareExchange(&protection->Stop, 0, 0) != 0) {
            break;
        }
    }

    PsTerminateSystemThread(STATUS_SUCCESS);
}

static VOID DmsfzFreeProtection(_In_ __drv_freesMem(Mem) PDMSFZ_PROTECTION protection)
{
    if (protection->Engine != NULL) {
        dmsfz_engine_destroy(protection->Engine);
    }
    ExFreePoolWithTag(protection, DMSFZ_PROTECTION_TAG);
}

static NTSTATUS DmsfzCreateProtection(_In_ PDMSFZ_FILTER_EXTENSION extension, _In_ ULONG overlayMb,
    _Outptr_result_maybenull_ PDMSFZ_PROTECTION *result)
{
    *result = NULL;

    GET_LENGTH_INFORMATION lengthInfo;
    RtlZeroMemory(&lengthInfo, sizeof(lengthInfo));
    NTSTATUS status = DmsfzSyncDeviceControl(extension->LowerDevice, IOCTL_DISK_GET_LENGTH_INFO, &lengthInfo, sizeof(lengthInfo));
    if (!NT_SUCCESS(status)) {
        return status;
    }

    DISK_GEOMETRY geometry;
    RtlZeroMemory(&geometry, sizeof(geometry));
    ULONG sectorSize = 512;
    if (NT_SUCCESS(DmsfzSyncDeviceControl(extension->LowerDevice, IOCTL_DISK_GET_DRIVE_GEOMETRY, &geometry, sizeof(geometry)))
        && geometry.BytesPerSector != 0) {
        sectorSize = geometry.BytesPerSector;
    }
    if (sectorSize != 512 && sectorSize != 4096) {
        return STATUS_NOT_SUPPORTED;
    }

    ULONG64 volumeBytes = (ULONG64)lengthInfo.Length.QuadPart;
    volumeBytes -= volumeBytes % sectorSize;
    if (volumeBytes == 0) {
        return STATUS_NOT_SUPPORTED;
    }

    PDMSFZ_PROTECTION protection = (PDMSFZ_PROTECTION)ExAllocatePool2(POOL_FLAG_NON_PAGED, sizeof(*protection), DMSFZ_PROTECTION_TAG);
    if (protection == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    protection->Extension = extension;
    protection->VolumeBytes = volumeBytes;
    protection->SectorSize = sectorSize;
    KeInitializeSpinLock(&protection->QueueLock);
    InitializeListHead(&protection->Queue);
    KeInitializeEvent(&protection->QueueEvent, SynchronizationEvent, FALSE);

    dmsfz_platform platform;
    DmsfzKernelPlatformInit(&platform);

    dmsfz_ram_overlay_config ramConfig;
    RtlZeroMemory(&ramConfig, sizeof(ramConfig));
    ramConfig.capacity_bytes = (uint64_t)overlayMb * 1024u * 1024u;

    dmsfz_overlay_backend backend;
    dmsfz_status engineStatus = dmsfz_overlay_ram_create(&platform, &ramConfig, &backend);
    if (DMSFZ_FAILED(engineStatus)) {
        DmsfzFreeProtection(protection);
        return DmsfzStatusFromEngine(engineStatus);
    }

    dmsfz_engine_config config;
    dmsfz_engine_config_init(&config);
    config.platform = platform;
    config.base.context = extension;
    config.base.read = DmsfzBaseRead;
    config.backend = backend;
    config.volume_size_bytes = volumeBytes;
    config.sector_size = sectorSize;
    /* Trims are absorbed: overlay blocks keep their data and nothing reaches the base volume (decision OQ-D8 is still open). */
    config.flags = DMSFZ_ENGINE_FLAG_DISCARD_NOOP;

    engineStatus = dmsfz_engine_create(&config, &protection->Engine);
    if (DMSFZ_FAILED(engineStatus)) {
        /* On failure the caller still owns the backend. */
        backend.destroy(backend.context);
        DmsfzFreeProtection(protection);
        return DmsfzStatusFromEngine(engineStatus);
    }

    HANDLE thread = NULL;
    OBJECT_ATTRIBUTES attributes;
    InitializeObjectAttributes(&attributes, NULL, OBJ_KERNEL_HANDLE, NULL, NULL);
    status = PsCreateSystemThread(&thread, THREAD_ALL_ACCESS, &attributes, NULL, NULL, DmsfzWorker, protection);
    if (!NT_SUCCESS(status)) {
        DmsfzFreeProtection(protection);
        return status;
    }
    status = ObReferenceObjectByHandle(thread, THREAD_ALL_ACCESS, *PsThreadType, KernelMode, (PVOID *)&protection->Worker, NULL);
    if (!NT_SUCCESS(status)) {
        /* Nothing was queued yet: stop the thread, wait for it through its handle, and free everything. */
        InterlockedExchange(&protection->Stop, 1);
        KeSetEvent(&protection->QueueEvent, IO_NO_INCREMENT, FALSE);
        (VOID)ZwWaitForSingleObject(thread, FALSE, NULL);
        ZwClose(thread);
        DmsfzFreeProtection(protection);
        return status;
    }
    ZwClose(thread);

    *result = protection;
    return STATUS_SUCCESS;
}

VOID DmsfzProtectionStart(_Inout_ PDMSFZ_FILTER_EXTENSION extension)
{
    if (extension->Protection != NULL) {
        return;
    }

    ULONG required = 0;
    DEVPROPTYPE type = DEVPROP_TYPE_EMPTY;
    RtlZeroMemory(extension->InstanceId, sizeof(extension->InstanceId));
    NTSTATUS status = IoGetDevicePropertyData(extension->PhysicalDevice, &DEVPKEY_Device_InstanceId, LOCALE_NEUTRAL, 0,
        sizeof(extension->InstanceId) - sizeof(WCHAR), extension->InstanceId, &required, &type);
    if (!NT_SUCCESS(status) || type != DEVPROP_TYPE_STRING) {
        extension->InstanceId[0] = L'\0';
    }

    if (extension->InstanceId[0] == L'\0') {
        /* Without its instance id the volume cannot be matched to the configuration: report why it passes through. */
        extension->ProtectionState = DMSFZ_VOLUME_PASS_THROUGH;
        extension->ProtectionError = NT_SUCCESS(status) ? STATUS_INVALID_DEVICE_STATE : status;
        return;
    }

    ULONG overlayMb = 0;
    status = DmsfzConfiguredOverlayMb(extension->InstanceId, &overlayMb);
    if (!NT_SUCCESS(status)) {
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = status;
        return;
    }
    if (overlayMb == 0) {
        extension->ProtectionState = DMSFZ_VOLUME_PASS_THROUGH;
        extension->ProtectionError = STATUS_SUCCESS;
        return;
    }
    overlayMb = max(DMSFZ_MIN_OVERLAY_MB, min(overlayMb, DmsfzOverlayMemoryCapMb()));

    PDMSFZ_PROTECTION protection = NULL;
    status = DmsfzCreateProtection(extension, overlayMb, &protection);
    if (!NT_SUCCESS(status)) {
        /* Fail open: the volume works unprotected, and the status IOCTL reports why. */
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = status;
        return;
    }

    extension->ProtectionState = DMSFZ_VOLUME_PROTECTED;
    extension->ProtectionError = STATUS_SUCCESS;
    /* Published last: from here on the dispatch routines queue this volume's reads and writes. */
    InterlockedExchangePointer((PVOID volatile *)&extension->Protection, protection);
}

VOID DmsfzProtectionStop(_Inout_ PDMSFZ_FILTER_EXTENSION extension)
{
    PDMSFZ_PROTECTION protection = (PDMSFZ_PROTECTION)InterlockedExchangePointer((PVOID volatile *)&extension->Protection, NULL);
    if (protection == NULL) {
        return;
    }

    InterlockedExchange(&protection->Stop, 1);
    KeSetEvent(&protection->QueueEvent, IO_NO_INCREMENT, FALSE);
    (VOID)KeWaitForSingleObject(protection->Worker, Executive, KernelMode, FALSE, NULL);
    ObDereferenceObject(protection->Worker);

    /* The overlay, and with it every change made while the volume was frozen, is discarded here. */
    DmsfzFreeProtection(protection);
}

NTSTATUS DmsfzProtectionQueue(_In_ PDMSFZ_FILTER_EXTENSION extension, _Inout_ PIRP irp)
{
    PDMSFZ_PROTECTION protection = extension->Protection;
    KIRQL oldIrql;

    IoMarkIrpPending(irp);
    /*
     * Insert and signal under the queue lock: the worker cannot take this request, complete it and drop the remove lock (after which
     * REMOVE may free the protection) until the lock is released, so the event is never touched after the protection is gone.
     */
    KeAcquireSpinLock(&protection->QueueLock, &oldIrql);
    InsertTailList(&protection->Queue, &irp->Tail.Overlay.ListEntry);
    KeSetEvent(&protection->QueueEvent, IO_NO_INCREMENT, FALSE);
    KeReleaseSpinLock(&protection->QueueLock, oldIrql);
    return STATUS_PENDING;
}

static BOOLEAN DmsfzIsRefusedWhileFrozen(_In_ ULONG code)
{
    switch (code) {
    /* Pass-through commands could write the disk below the volume, outside the overlay. */
    case IOCTL_SCSI_PASS_THROUGH:
    case IOCTL_SCSI_PASS_THROUGH_DIRECT:
    case IOCTL_SCSI_PASS_THROUGH_EX:
    case IOCTL_SCSI_PASS_THROUGH_DIRECT_EX:
    case IOCTL_ATA_PASS_THROUGH:
    case IOCTL_ATA_PASS_THROUGH_DIRECT:
    case IOCTL_SCSI_MINIPORT:
    case IOCTL_STORAGE_PROTOCOL_COMMAND:
    /* Firmware updates and media reinitialisation change or erase the device below. */
    case IOCTL_STORAGE_FIRMWARE_DOWNLOAD:
    case IOCTL_STORAGE_FIRMWARE_ACTIVATE:
    case IOCTL_STORAGE_REINITIALIZE_MEDIA:
    /* Layout and media changes would modify the baseline outside the overlay (DRIVER_DESIGN.md section 6). */
    case IOCTL_DISK_SET_DRIVE_LAYOUT:
    case IOCTL_DISK_SET_DRIVE_LAYOUT_EX:
    case IOCTL_DISK_CREATE_DISK:
    case IOCTL_DISK_DELETE_DRIVE_LAYOUT:
    case IOCTL_DISK_GROW_PARTITION:
    case IOCTL_DISK_SET_PARTITION_INFO:
    case IOCTL_DISK_SET_PARTITION_INFO_EX:
    case IOCTL_DISK_FORMAT_TRACKS:
    case IOCTL_DISK_FORMAT_TRACKS_EX:
    case IOCTL_DISK_REASSIGN_BLOCKS:
    case IOCTL_DISK_REASSIGN_BLOCKS_EX:
    case IOCTL_DISK_COPY_DATA:
        return TRUE;
    default:
        return FALSE;
    }
}

BOOLEAN DmsfzProtectionFilterIoctl(_In_ PDMSFZ_FILTER_EXTENSION extension, _Inout_ PIRP irp, _Out_ NTSTATUS *status)
{
    UNREFERENCED_PARAMETER(extension);
    PIO_STACK_LOCATION stack = IoGetCurrentIrpStackLocation(irp);
    ULONG code = stack->Parameters.DeviceIoControl.IoControlCode;

    *status = STATUS_SUCCESS;

    if (code == IOCTL_STORAGE_MANAGE_DATA_SET_ATTRIBUTES) {
        if (stack->Parameters.DeviceIoControl.InputBufferLength < sizeof(DEVICE_MANAGE_DATA_SET_ATTRIBUTES)) {
            *status = STATUS_INVALID_PARAMETER;
        } else {
            DEVICE_DATA_MANAGEMENT_SET_ACTION action =
                ((PDEVICE_MANAGE_DATA_SET_ATTRIBUTES)irp->AssociatedIrp.SystemBuffer)->Action;
            if ((action & DeviceDsmActionFlag_NonDestructive) != 0) {
                /* A non-destructive action (a query) may go down (Microsoft: forward non-destructive, fail the others). */
                return FALSE;
            }
            /* A trim is absorbed: nothing reaches the base volume. Any other destructive action is refused. */
            *status = (action == DeviceDsmAction_Trim) ? STATUS_SUCCESS : STATUS_INVALID_DEVICE_REQUEST;
        }
    }
#ifdef IOCTL_STORAGE_MANAGE_BYPASS_IO
    else if (code == IOCTL_STORAGE_MANAGE_BYPASS_IO) {
        /* BypassIO would let reads skip this filter and return baseline data for redirected blocks: veto it. */
        *status = STATUS_NOT_SUPPORTED;
    }
#endif
    else if (DmsfzIsRefusedWhileFrozen(code)) {
        *status = STATUS_ACCESS_DENIED;
    } else {
        return FALSE;
    }

    irp->IoStatus.Status = *status;
    irp->IoStatus.Information = 0;
    IoCompleteRequest(irp, IO_NO_INCREMENT);
    return TRUE;
}

VOID DmsfzProtectionFillStatus(_In_ PDMSFZ_FILTER_EXTENSION extension, _Out_ DMSFZ_VOLUME_STATUS *status)
{
    RtlZeroMemory(status, sizeof(*status));
    (VOID)RtlStringCchCopyW(status->InstanceId, DMSFZ_INSTANCE_ID_CHARS, extension->InstanceId);
    status->State = extension->ProtectionState;
    status->LastError = extension->ProtectionError;

    PDMSFZ_PROTECTION protection = extension->Protection;
    if (protection == NULL) {
        return;
    }

    dmsfz_overlay_status overlay;
    dmsfz_engine_get_overlay_status(protection->Engine, &overlay);
    status->Level = overlay.level;
    status->SectorSize = protection->SectorSize;
    status->VolumeBytes = protection->VolumeBytes;
    status->OverlayMaxBytes = overlay.max_bytes;
    status->OverlayUsedBytes = overlay.used_bytes;
    status->WritesRedirected = (ULONG64)InterlockedCompareExchange64(&protection->WritesRedirected, 0, 0);
    status->WritesFailed = (ULONG64)InterlockedCompareExchange64(&protection->WritesFailed, 0, 0);
    status->ReadsServed = (ULONG64)InterlockedCompareExchange64(&protection->ReadsServed, 0, 0);
}
