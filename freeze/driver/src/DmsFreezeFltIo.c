/*
 * DMS Freeze volume filter: the raw-extent medium (portable: compiled into the driver and into the user-mode test driver\tests\test_overlay_io.c).
 *
 * Everything the filter itself reads or writes on the protected volume (the baseline for copy-on-write reads, the control block, the
 * disk overlay, pass-through segments of a split request) is sent to extension->LowerDevice, never to the filter's own device object,
 * so none of it is redirected again. The only volume offsets ever written this way are those of the layout's extents
 * (DRIVER_DESIGN.md section 12, rule 6: no other baseline write exists). Runs at PASSIVE_LEVEL, from the worker thread, the volume start
 * path or the control device's IOCTL; every buffer is nonpaged.
 */
#include "DmsFreezeFlt.h"

#define DMSFZ_MEDIUM_TAG 'mZFD'
#define DMSFZ_MEDIUM_UNIT 4096u

/* ---- the raw-extent medium ---------------------------------------------------------------------------------------------------- */

typedef struct _DMSFZ_MEDIUM_PART {
    ULONG64 Offset;   /* volume byte offset of the extent */
    ULONG64 Length;
    ULONG64 Start;    /* offset of the extent inside the logical medium */
} DMSFZ_MEDIUM_PART;

struct _DMSFZ_MEDIUM {
    PDEVICE_OBJECT Lower;
    ULONG Count;
    ULONG64 Total;
    PDMSFZ_IO_DIAG Diag;        /* overlay medium only: where failures of the raw transfers are recorded */
    BOOLEAN IsOverlay;
    volatile LONG LastStatus;   /* NTSTATUS of the last failed transfer (diagnostics: why a control block read or commit failed) */
    DMSFZ_MEDIUM_PART Part[ANYSIZE_ARRAY];
};

NTSTATUS DmsfzMediumCreate(_In_ PDEVICE_OBJECT lower, _In_ const DMSFZ_LAYOUT *layout, _In_ ULONG kind,
    _Outptr_ PDMSFZ_MEDIUM *medium)
{
    ULONG count = 0;
    *medium = NULL;

    for (ULONG i = 0; i < layout->ExtentCount; i++) {
        if (layout->Extents[i].Kind == kind) {
            count++;
        }
    }
    if (count == 0) {
        return STATUS_NOT_FOUND;
    }

    SIZE_T bytes = FIELD_OFFSET(DMSFZ_MEDIUM, Part) + (SIZE_T)count * sizeof(DMSFZ_MEDIUM_PART);
    PDMSFZ_MEDIUM result = (PDMSFZ_MEDIUM)ExAllocatePool2(POOL_FLAG_NON_PAGED, bytes, DMSFZ_MEDIUM_TAG);
    if (result == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    result->Lower = lower;
    result->Count = count;
    ULONG64 total = 0;
    ULONG index = 0;
    for (ULONG i = 0; i < layout->ExtentCount; i++) {
        if (layout->Extents[i].Kind == kind) {
            result->Part[index].Offset = layout->Extents[i].Offset;
            result->Part[index].Length = layout->Extents[i].Length;
            result->Part[index].Start = total;
            total += layout->Extents[i].Length;
            index++;
        }
    }
    result->Total = total;
    *medium = result;
    return STATUS_SUCCESS;
}

VOID DmsfzMediumDestroy(_In_ __drv_freesMem(Mem) PDMSFZ_MEDIUM medium)
{
    ExFreePoolWithTag(medium, DMSFZ_MEDIUM_TAG);
}

NTSTATUS DmsfzMediumLastStatus(_In_ PDMSFZ_MEDIUM medium)
{
    return (NTSTATUS)medium->LastStatus;
}

ULONG64 DmsfzMediumSize(_In_ PDMSFZ_MEDIUM medium)
{
    return medium->Total;
}

static dmsfz_status DmsfzMediumTransfer(_In_ PDMSFZ_MEDIUM medium, _In_ UCHAR major, _In_ ULONG64 offset, _Inout_ PVOID buffer,
    _In_ size_t length)
{
    PUCHAR cursor = (PUCHAR)buffer;
    ULONG64 remaining = length;

    if (offset > medium->Total || remaining > medium->Total - offset) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    /* The last part that starts at or before `offset` (parts are in increasing Start order). */
    ULONG low = 0;
    ULONG high = medium->Count;
    while (high - low > 1) {
        ULONG mid = low + (high - low) / 2;
        if (medium->Part[mid].Start <= offset) {
            low = mid;
        } else {
            high = mid;
        }
    }

    for (ULONG i = low; remaining > 0 && i < medium->Count; i++) {
        ULONG64 inside = offset - medium->Part[i].Start;
        ULONG64 n = min(remaining, medium->Part[i].Length - inside);
        NTSTATUS status = DmsfzRawTransfer(medium->Lower, major, medium->Part[i].Offset + inside, cursor, n);
        if (!NT_SUCCESS(status)) {
            InterlockedExchange(&medium->LastStatus, (LONG)status);
            if (medium->IsOverlay) {
                DmsfzDiagRecord(medium->Diag, major == IRP_MJ_WRITE ? DMSFZ_STEP_RAW_WRITE : DMSFZ_STEP_RAW_READ, status);
            }
            return status == STATUS_INSUFFICIENT_RESOURCES ? DMSFZ_STATUS_INSUFFICIENT_RESOURCES : DMSFZ_STATUS_OVERLAY_IO_ERROR;
        }
        cursor += n;
        offset += n;
        remaining -= n;
    }
    return remaining == 0 ? DMSFZ_STATUS_OK : DMSFZ_STATUS_OVERLAY_IO_ERROR;
}

static dmsfz_status DmsfzMediumRead(void *context, uint64_t offset, void *buffer, size_t length)
{
    PDMSFZ_MEDIUM medium = (PDMSFZ_MEDIUM)context;
    ULONG64 base = offset & ~(ULONG64)(DMSFZ_MEDIUM_UNIT - 1u);

    /*
     * The device below accepts only whole sectors. The engine's disk backend reads the 128-byte header of the previous session once, to
     * classify it: that read is served from the 4096-byte unit that holds it (4096 is a multiple of both sector sizes).
     */
    if (length != 0 && length < DMSFZ_MEDIUM_UNIT && offset + length <= base + DMSFZ_MEDIUM_UNIT && base + DMSFZ_MEDIUM_UNIT <= medium->Total &&
        ((offset | length) & (DMSFZ_MEDIUM_UNIT - 1u)) != 0) {
        PUCHAR unit = (PUCHAR)ExAllocatePool2(POOL_FLAG_NON_PAGED, DMSFZ_MEDIUM_UNIT, DMSFZ_MEDIUM_TAG);
        if (unit == NULL) {
            return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
        }
        dmsfz_status status = DmsfzMediumTransfer(medium, IRP_MJ_READ, base, unit, DMSFZ_MEDIUM_UNIT);
        if (status == DMSFZ_STATUS_OK) {
            RtlCopyMemory(buffer, unit + (offset - base), length);
        }
        ExFreePoolWithTag(unit, DMSFZ_MEDIUM_TAG);
        return status;
    }
    return DmsfzMediumTransfer(medium, IRP_MJ_READ, offset, buffer, length);
}

static dmsfz_status DmsfzMediumWrite(void *context, uint64_t offset, const void *buffer, size_t length)
{
    /* The write callback has a const buffer; the transfer routine does not modify it for a write. */
    return DmsfzMediumTransfer((PDMSFZ_MEDIUM)context, IRP_MJ_WRITE, offset, (PVOID)buffer, length);
}

static dmsfz_status DmsfzMediumFlushOp(void *context)
{
    PDMSFZ_MEDIUM medium = (PDMSFZ_MEDIUM)context;
    NTSTATUS status = DmsfzRawFlush(medium->Lower);
    if (!NT_SUCCESS(status)) {
        InterlockedExchange(&medium->LastStatus, (LONG)status);
        if (medium->IsOverlay) {
            DmsfzDiagRecord(medium->Diag, DMSFZ_STEP_RAW_FLUSH, status);
        }
    }
    return NT_SUCCESS(status) ? DMSFZ_STATUS_OK : DMSFZ_STATUS_OVERLAY_IO_ERROR;
}

static dmsfz_status DmsfzMediumGetSize(void *context, uint64_t *size)
{
    *size = ((PDMSFZ_MEDIUM)context)->Total;
    return DMSFZ_STATUS_OK;
}

VOID DmsfzMediumSetDiag(_In_ PDMSFZ_MEDIUM medium, _In_opt_ PDMSFZ_IO_DIAG diag, _In_ BOOLEAN isOverlay)
{
    medium->Diag = diag;
    medium->IsOverlay = isOverlay;
}

VOID DmsfzDiagInitialize(_Out_ PDMSFZ_IO_DIAG diag)
{
    RtlZeroMemory(diag, sizeof(*diag));
    diag->FirstStep = -1;
}

/* The first failure wins (it is the root cause: the later ones follow from it); every failure is counted. */
VOID DmsfzDiagRecord(_In_opt_ PDMSFZ_IO_DIAG diag, _In_ ULONG step, _In_ NTSTATUS status)
{
    if (diag == NULL || step >= DMSFZ_STEP_COUNT) {
        return;
    }
    if (InterlockedCompareExchange(&diag->FirstStep, (LONG)step, -1) == -1) {
        InterlockedExchange(&diag->FirstStatus, (LONG)status);
    }
    InterlockedIncrement(&diag->Counts[step]);
}

VOID DmsfzMediumFileOps(_In_ PDMSFZ_MEDIUM medium, _Out_ dmsfz_file_ops *ops)
{
    RtlZeroMemory(ops, sizeof(*ops));
    ops->context = medium;
    ops->read = DmsfzMediumRead;
    ops->write = DmsfzMediumWrite;
    ops->flush = DmsfzMediumFlushOp;
    ops->get_size = DmsfzMediumGetSize;
    /* No set_size: the extents are preallocated files, a stale overlay's space is simply overwritten (and unreadable: wrong key). */
    ops->set_size = NULL;
}
