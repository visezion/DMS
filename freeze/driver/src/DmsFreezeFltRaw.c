/*
 * DMS Freeze volume filter: synchronous I/O to the device BELOW the filter.
 *
 * Everything the filter itself reads or writes on the protected volume (the baseline for copy-on-write reads, the control block, the
 * disk overlay, pass-through segments of a split request) is sent to extension->LowerDevice, never to the filter's own device object,
 * so none of it is redirected again. The only volume offsets ever written this way are those of the layout's extents
 * (DRIVER_DESIGN.md section 12, rule 6: no other baseline write exists). Runs at PASSIVE_LEVEL, from the worker thread, the volume start
 * path or the control device's IOCTL; every buffer is nonpaged. The raw-extent medium built on top is in DmsFreezeFltIo.c.
 */
#include "DmsFreezeFlt.h"

#define DMSFZ_RAW_CHUNK (1024u * 1024u)
NTSTATUS DmsfzSyncDeviceControl(_In_ PDEVICE_OBJECT device, _In_ ULONG code, _Out_writes_bytes_(outputLength) PVOID output,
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

NTSTATUS DmsfzRawTransfer(_In_ PDEVICE_OBJECT lower, _In_ UCHAR majorFunction, _In_ ULONG64 offset,
    _Inout_updates_bytes_opt_(length) PVOID buffer, _In_ ULONG64 length)
{
    PUCHAR cursor = (PUCHAR)buffer;

    if (majorFunction != IRP_MJ_READ && majorFunction != IRP_MJ_WRITE) {
        return STATUS_INVALID_PARAMETER;
    }
    if (length != 0 && buffer == NULL) {
        return STATUS_INVALID_PARAMETER;
    }

    while (length > 0) {
        ULONG chunk = (ULONG)min(length, (ULONG64)DMSFZ_RAW_CHUNK);
        KEVENT event;
        IO_STATUS_BLOCK ioStatus;
        LARGE_INTEGER position;
        position.QuadPart = (LONGLONG)offset;
        KeInitializeEvent(&event, NotificationEvent, FALSE);

        PIRP irp = IoBuildSynchronousFsdRequest(majorFunction, lower, cursor, chunk, &position, &event, &ioStatus);
        if (irp == NULL) {
            return STATUS_INSUFFICIENT_RESOURCES;
        }
        IoGetNextIrpStackLocation(irp)->Flags |= SL_OVERRIDE_VERIFY_VOLUME;

        NTSTATUS status = IoCallDriver(lower, irp);
        if (status == STATUS_PENDING) {
            (VOID)KeWaitForSingleObject(&event, Executive, KernelMode, FALSE, NULL);
            status = ioStatus.Status;
        }
        if (!NT_SUCCESS(status)) {
            return status;
        }
        if (ioStatus.Information != chunk) {
            return STATUS_IO_DEVICE_ERROR;
        }

        cursor += chunk;
        offset += chunk;
        length -= chunk;
    }
    return STATUS_SUCCESS;
}

NTSTATUS DmsfzRawFlush(_In_ PDEVICE_OBJECT lower)
{
    KEVENT event;
    IO_STATUS_BLOCK ioStatus;
    KeInitializeEvent(&event, NotificationEvent, FALSE);

    PIRP irp = IoBuildSynchronousFsdRequest(IRP_MJ_FLUSH_BUFFERS, lower, NULL, 0, NULL, &event, &ioStatus);
    if (irp == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    NTSTATUS status = IoCallDriver(lower, irp);
    if (status == STATUS_PENDING) {
        (VOID)KeWaitForSingleObject(&event, Executive, KernelMode, FALSE, NULL);
        status = ioStatus.Status;
    }
    return status;
}
