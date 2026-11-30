/*
 * DMS Freeze volume filter: protection of a configured volume (Phase 6, protocol 3). See DmsFreezeFlt.h, freeze/docs/PHASE6_DESIGN.md and
 * freeze/docs/DRIVER_DESIGN.md.
 *
 * When a configured volume starts the driver reads its layout (pass-through extents, control extent, overlay), reads and advances the
 * persistent control block to decide whether this boot is frozen or thawed, and, if frozen, creates a storage engine with a RAM overlay or
 * an encrypted overlay on the layout's raw extents and a worker thread. From then on the volume's reads, writes and flushes are
 * answered as follows (DmsfzProtectionDispatch):
 * - a request entirely inside the pass-through extents goes straight down, unchanged (counted as PassThroughWrites for writes);
 * - anything else is queued to the worker, which runs at PASSIVE_LEVEL and splits the request at extent boundaries: segments inside
 *   extents go to the device below (never through this filter), the rest go through the engine (writes into the overlay, reads return
 *   the overlay view). The base volume is only ever read by the engine; the only volume bytes this driver ever writes are the layout's
 *   extents (the control block, the overlay medium, and pass-through writes by the file system itself).
 * Rules kept here:
 * - fail open: if the layout or the overlay cannot be used the volume passes through and the failure is reported (state, NTSTATUS, flags);
 * - an overlay that is full fails writes with STATUS_DISK_FULL and never writes the base volume;
 * - requests that could change the base volume outside reads and writes (TRIM, pass-through, layout changes) are refused or absorbed;
 * - the data path of a frozen volume touches no pageable code or data and never waits for the memory manager: this driver has no
 *   pageable section, allocations are nonpaged and fail instead of waiting, the RAM overlay of a system volume and the engine's
 *   scratch images are reserved at start, and CNG runs in its dispatch-level (resident) mode. A frozen system volume's paging reads
 *   (code and data in sections) are ordinary read requests for the worker, which never page-faults on this volume.
 */
#include "DmsFreezeFlt.h"

#include <ntddstor.h>
#include <ntdddisk.h>
#include <ntddscsi.h>
#include <ntstrsafe.h>

#include "dmsfz_crc32c.h"

/* Defines (rather than declares) DEVPKEY_Device_InstanceId in this file only. The storage headers above must come first. */
#include <initguid.h>
#include <devpkey.h>

/* Documented and exported; declared in ntifs.h, which cannot be included together with ntddk.h. */
NTSYSAPI NTSTATUS NTAPI ZwWaitForSingleObject(_In_ HANDLE Handle, _In_ BOOLEAN Alertable, _In_opt_ PLARGE_INTEGER Timeout);

#define DMSFZ_PROTECTION_TAG 'pZFD'
#define DMSFZ_REGISTRY_TAG 'rZFD'
#define DMSFZ_MAX_PARAMETER_BYTES 32768u
#define DMSFZ_ENGINE_BLOCK_BYTES 4096u
#define DMSFZ_DISK_HEADER_BYTES 4096u
#define DMSFZ_MIN_DISK_OVERLAY_BYTES (64u * 1024u)

#define DMSFZ_TRACE(...) DbgPrintEx(DPFLTR_IHVDRIVER_ID, DPFLTR_ERROR_LEVEL, "DmsFreezeFlt: " __VA_ARGS__)

struct _DMSFZ_PROTECTION {
    PDMSFZ_FILTER_EXTENSION Extension;
    DMSFZ_SCRATCH_POOL Scratch;
    dmsfz_platform Platform;
    PDMSFZ_LAYOUT Layout;                  /* NULL for the legacy RAM overlay */
    PDMSFZ_MEDIUM ControlMedium;
    PDMSFZ_MEDIUM OverlayMedium;
    dmsfz_ctl *Ctl;
    dmsfz_engine *Engine;                  /* NULL while this session is thawed or the overlay could not be created */
    BOOLEAN Frozen;                        /* requests are redirected: the worker runs and Engine is set */
    BOOLEAN SystemVolume;
    ULONG OverlayType;                     /* DMSFZ_OVERLAY_TYPE_* */
    ULONG Flags;                           /* DMSFZ_VOLFLAG_* known to the protection */
    ULONG SessionMode;                     /* DMSFZ_SESSION_* */
    ULONG ControlStatus;                   /* DMSFZ_CONTROL_* */
    ULONG64 Generation;
    ULONG64 VolumeBytes;
    ULONG SectorSize;
    KSPIN_LOCK QueueLock;
    LIST_ENTRY Queue;
    KEVENT QueueEvent;
    volatile LONG Stop;
    PKTHREAD Worker;
    volatile LONG64 WritesRedirected;
    volatile LONG64 WritesFailed;
    volatile LONG64 ReadsServed;
    volatile LONG64 PassThroughWrites;
    /* Deferred decision: a layout volume decides frozen or thawed on its worker, once the volume is online (see DmsfzTryDecide). */
    volatile LONG Pending;                 /* 1 until the session is decided; I/O is held (queued) meanwhile */
    ULONG ReadFailures;                    /* I/O-triggered decision attempts that failed on a control block read error */
    ULONG DiagFlags;                       /* DMSFZ_VOLFLAG_CONTROL_READ_A/B_FAILED, COMMIT_FAILED of the last attempt */
    volatile LONG ControlNtStatus;         /* NTSTATUS behind DiagFlags */
    DMSFZ_IO_DIAG Diag;                    /* overlay I/O chain: first failing step and counters per step */
    DMSFZ_CRYPTO_REPORT CryptoReport;      /* which cipher mode runs, and the failed trials before it */
};

#define DMSFZ_MAX_DECISION_ATTEMPTS 3u     /* I/O-triggered attempts that may fail on read errors before the fail-safe default is used */

static UNICODE_STRING DmsfzVolumesKeyPath;
static UNICODE_STRING DmsfzLayoutKeyPath;
static UNICODE_STRING DmsfzDiagnosticsKeyPath;
static BOOLEAN DmsfzBootStart;

static NTSTATUS DmsfzBuildPath(_In_ PUNICODE_STRING registryPath, _In_ PCWSTR suffix, _Out_ PUNICODE_STRING path)
{
    SIZE_T suffixBytes = wcslen(suffix) * sizeof(WCHAR);
    SIZE_T length = registryPath->Length + suffixBytes + sizeof(WCHAR);

    RtlZeroMemory(path, sizeof(*path));
    if (length > MAXUSHORT) {
        return STATUS_NAME_TOO_LONG;
    }
    path->Buffer = (PWCH)ExAllocatePool2(POOL_FLAG_NON_PAGED, length, DMSFZ_REGISTRY_TAG);
    if (path->Buffer == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    path->MaximumLength = (USHORT)length;
    (VOID)RtlAppendUnicodeStringToString(path, registryPath);
    (VOID)RtlAppendUnicodeToString(path, suffix);
    return STATUS_SUCCESS;
}

static VOID DmsfzFreePath(_Inout_ PUNICODE_STRING path)
{
    if (path->Buffer != NULL) {
        ExFreePoolWithTag(path->Buffer, DMSFZ_REGISTRY_TAG);
        RtlZeroMemory(path, sizeof(*path));
    }
}

NTSTATUS DmsfzProtectionInitialize(_In_ PUNICODE_STRING registryPath)
{
    NTSTATUS status = DmsfzBuildPath(registryPath, L"\\Parameters\\Volumes", &DmsfzVolumesKeyPath);
    if (NT_SUCCESS(status)) {
        status = DmsfzBuildPath(registryPath, L"\\Parameters\\Layout", &DmsfzLayoutKeyPath);
    }
    if (NT_SUCCESS(status)) {
        status = DmsfzBuildPath(registryPath, L"\\Parameters\\Diagnostics", &DmsfzDiagnosticsKeyPath);
    }
    if (!NT_SUCCESS(status)) {
        DmsfzProtectionCleanup();
        return status;
    }

    /* Boot start (Start = 0) is read from the service key: the boot flag of a system volume. Never an error: unknown means not boot. */
    OBJECT_ATTRIBUTES attributes;
    InitializeObjectAttributes(&attributes, registryPath, OBJ_KERNEL_HANDLE | OBJ_CASE_INSENSITIVE, NULL, NULL);
    HANDLE key = NULL;
    if (NT_SUCCESS(ZwOpenKey(&key, KEY_QUERY_VALUE, &attributes))) {
        UNICODE_STRING name = RTL_CONSTANT_STRING(L"Start");
        struct {
            KEY_VALUE_PARTIAL_INFORMATION Information;
            ULONG Room;
        } query;
        ULONG returned = 0;
        RtlZeroMemory(&query, sizeof(query));
        if (NT_SUCCESS(ZwQueryValueKey(key, &name, KeyValuePartialInformation, &query, sizeof(query), &returned)) &&
            query.Information.Type == REG_DWORD && query.Information.DataLength == sizeof(ULONG)) {
            ULONG start = 0;
            RtlCopyMemory(&start, query.Information.Data, sizeof(start));
            DmsfzBootStart = (start == 0);
        }
        ZwClose(key);
    }
    return STATUS_SUCCESS;
}

VOID DmsfzProtectionCleanup(VOID)
{
    DmsfzFreePath(&DmsfzVolumesKeyPath);
    DmsfzFreePath(&DmsfzLayoutKeyPath);
    DmsfzFreePath(&DmsfzDiagnosticsKeyPath);
}

/*
 * Reads one registry value of the Parameters subkey `keyPath`, named `name`. STATUS_OBJECT_NAME_NOT_FOUND when the key or the value
 * does not exist. On success *base is a nonpaged allocation (free it with ExFreePoolWithTag(.., DMSFZ_REGISTRY_TAG)) and *data points
 * into it. Boot-time safe: the SYSTEM hive only, no file system.
 */
static NTSTATUS DmsfzQueryParameter(_In_ PUNICODE_STRING keyPath, _In_ PCWSTR name, _Out_ PULONG type,
    _Outptr_result_nullonfailure_ PVOID *base, _Outptr_result_nullonfailure_ PUCHAR *data, _Out_ PULONG dataLength)
{
    *type = 0;
    *base = NULL;
    *data = NULL;
    *dataLength = 0;
    if (keyPath->Buffer == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }

    OBJECT_ATTRIBUTES attributes;
    InitializeObjectAttributes(&attributes, keyPath, OBJ_KERNEL_HANDLE | OBJ_CASE_INSENSITIVE, NULL, NULL);
    HANDLE key = NULL;
    NTSTATUS status = ZwOpenKey(&key, KEY_QUERY_VALUE, &attributes);
    if (!NT_SUCCESS(status)) {
        return status == STATUS_OBJECT_PATH_NOT_FOUND ? STATUS_OBJECT_NAME_NOT_FOUND : status;
    }

    UNICODE_STRING valueName;
    RtlInitUnicodeString(&valueName, name);

    /* The header alone is too small for any value with data: the failure reports the size that is needed. */
    KEY_VALUE_PARTIAL_INFORMATION probe;
    ULONG needed = 0;
    RtlZeroMemory(&probe, sizeof(probe));
    status = ZwQueryValueKey(key, &valueName, KeyValuePartialInformation, &probe, sizeof(probe), &needed);
    if (status != STATUS_BUFFER_OVERFLOW && status != STATUS_BUFFER_TOO_SMALL && !NT_SUCCESS(status)) {
        ZwClose(key);
        return status;
    }
    if (needed < sizeof(probe) || needed > DMSFZ_MAX_PARAMETER_BYTES) {
        ZwClose(key);
        return STATUS_INVALID_PARAMETER;
    }

    PKEY_VALUE_PARTIAL_INFORMATION information =
        (PKEY_VALUE_PARTIAL_INFORMATION)ExAllocatePool2(POOL_FLAG_NON_PAGED, needed, DMSFZ_REGISTRY_TAG);
    if (information == NULL) {
        ZwClose(key);
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    ULONG returned = 0;
    status = ZwQueryValueKey(key, &valueName, KeyValuePartialInformation, information, needed, &returned);
    ZwClose(key);
    if (!NT_SUCCESS(status)) {
        ExFreePoolWithTag(information, DMSFZ_REGISTRY_TAG);
        return status;
    }
    *type = information->Type;
    *base = information;
    *data = information->Data;
    *dataLength = information->DataLength;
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

/* The base volume's only callback: a synchronous read from the device below. There is deliberately no write callback. */
static dmsfz_status DmsfzBaseRead(void *context, uint64_t offset, void *buffer, size_t length)
{
    PDMSFZ_FILTER_EXTENSION extension = (PDMSFZ_FILTER_EXTENSION)context;
    NTSTATUS status = DmsfzRawTransfer(extension->LowerDevice, IRP_MJ_READ, offset, buffer, length);
    if (status == STATUS_INSUFFICIENT_RESOURCES) {
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }
    return NT_SUCCESS(status) ? DMSFZ_STATUS_OK : DMSFZ_STATUS_BASE_IO_ERROR;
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
    case DMSFZ_STATUS_CTL_IO_ERROR:
        return STATUS_IO_DEVICE_ERROR;
    default:
        return STATUS_UNSUCCESSFUL;
    }
}

BOOLEAN DmsfzProtectionIsFrozen(_In_opt_ PDMSFZ_PROTECTION protection)
{
    return protection != NULL && protection->Frozen;
}

/* Pending is read first: Frozen is always set before Pending is cleared, so a reader that sees Pending clear also sees Frozen. */
BOOLEAN DmsfzProtectionHoldsIo(_In_opt_ PDMSFZ_PROTECTION protection)
{
    if (protection == NULL) {
        return FALSE;
    }
    if (InterlockedCompareExchange(&protection->Pending, 1, 1) != 0) {
        return TRUE;
    }
    return protection->Frozen;
}

/* ---- the worker ----------------------------------------------------------------------------------------------------------------- */

/*
 * TRIM (OQ-D8): dropped from the overlay only. The ranges are bytes of the volume; each is shrunk to whole sectors and the engine drops
 * the overlay copy of every block it covers completely (that space is reusable at once, which keeps a frozen volume that deletes files
 * from running its overlay full), after which those blocks read as the baseline. Nothing is forwarded, so the baseline is never trimmed.
 * Extents are never in a range NTFS trims (they are allocated files); even if one were, only overlay copies are dropped.
 */
static NTSTATUS DmsfzProcessTrim(_In_ PDMSFZ_PROTECTION protection, _In_ PIRP irp)
{
    PDEVICE_MANAGE_DATA_SET_ATTRIBUTES attributes = (PDEVICE_MANAGE_DATA_SET_ATTRIBUTES)irp->AssociatedIrp.SystemBuffer;
    PDEVICE_DATA_SET_RANGE ranges = (PDEVICE_DATA_SET_RANGE)((PUCHAR)attributes + attributes->DataSetRangesOffset);
    ULONG count = attributes->DataSetRangesLength / sizeof(DEVICE_DATA_SET_RANGE);
    ULONG sector = protection->SectorSize;

    for (ULONG i = 0; i < count; i++) {
        if (ranges[i].StartingOffset < 0) {
            continue;
        }
        ULONG64 start = (ULONG64)ranges[i].StartingOffset;
        ULONG64 end = start + ranges[i].LengthInBytes;
        if (end < start || start >= protection->VolumeBytes) {
            continue;
        }
        end = min(end, protection->VolumeBytes);
        start = (start + sector - 1u) / sector * sector;
        end = end / sector * sector;
        if (end > start) {
            (VOID)dmsfz_engine_discard(protection->Engine, start, end - start);
        }
    }
    return STATUS_SUCCESS;
}

static NTSTATUS DmsfzProcessTransfer(_In_ PDMSFZ_PROTECTION protection, _In_ PIRP irp, _In_ BOOLEAN isRead,
    _Out_ ULONG_PTR *information, _Out_ BOOLEAN *usedEngine)
{
    PIO_STACK_LOCATION stack = IoGetCurrentIrpStackLocation(irp);
    ULONG length = isRead ? stack->Parameters.Read.Length : stack->Parameters.Write.Length;
    ULONG64 offset = (ULONG64)(isRead ? stack->Parameters.Read.ByteOffset.QuadPart : stack->Parameters.Write.ByteOffset.QuadPart);
    BOOLEAN passedWrite = FALSE;

    *information = 0;
    *usedEngine = FALSE;
    if (length == 0) {
        return STATUS_SUCCESS;
    }
    if (irp->MdlAddress == NULL) {
        /* Volume stacks use direct I/O; a request without an MDL is not expected here. */
        return STATUS_INVALID_PARAMETER;
    }
    /* Paging requests use HighPagePriority: the mapping may fail under extreme pressure, and the request then fails, it never waits. */
    PUCHAR buffer = (PUCHAR)MmGetSystemAddressForMdlSafe(irp->MdlAddress, HighPagePriority | MdlMappingNoExecute);
    if (buffer == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }

    NTSTATUS status = STATUS_SUCCESS;
    ULONG64 done = 0;
    while (done < length) {
        int passThrough = 0;
        ULONG64 remaining = length - done;
        ULONG64 segment = (protection->Layout != NULL)
            ? DmsfzLayoutNextSegment(protection->Layout, offset + done, remaining, &passThrough)
            : remaining;

        if (passThrough) {
            /* Inside an extent: the device below, unchanged (also while frozen). Partial progress is reported through Information. */
            status = DmsfzRawTransfer(protection->Extension->LowerDevice, isRead ? IRP_MJ_READ : IRP_MJ_WRITE, offset + done,
                buffer + done, segment);
            if (NT_SUCCESS(status) && !isRead) {
                passedWrite = TRUE;
            }
        } else {
            *usedEngine = TRUE;
            dmsfz_status result = isRead ? dmsfz_engine_read(protection->Engine, offset + done, buffer + done, (size_t)segment)
                                         : dmsfz_engine_write(protection->Engine, offset + done, buffer + done, (size_t)segment);
            status = DmsfzStatusFromEngine(result);
            if (!NT_SUCCESS(status) && !isRead && status != STATUS_DISK_FULL) {
                DmsfzDiagRecord(&protection->Diag, DMSFZ_STEP_ENGINE_WRITE, status);
                if (protection->Diag.FirstStep == (LONG)DMSFZ_STEP_ENGINE_WRITE) {
                    InterlockedCompareExchange(&protection->Diag.FirstEngineCode, (LONG)result, 0);
                }
            }
        }
        if (!NT_SUCCESS(status)) {
            break;
        }
        done += segment;
    }
    *information = (ULONG_PTR)done;
    if (passedWrite) {
        InterlockedIncrement64(&protection->PassThroughWrites);
    }
    return status;
}

static VOID DmsfzProcessRequest(_In_ PDMSFZ_PROTECTION protection, _Inout_ PIRP irp)
{
    PIO_STACK_LOCATION stack = IoGetCurrentIrpStackLocation(irp);
    NTSTATUS status;
    ULONG_PTR information = 0;

    if (!protection->Frozen) {
        /* Held while the decision was pending, and the session turned out thawed (or the overlay could not be created: fail open). */
        IoSkipCurrentIrpStackLocation(irp);
        (VOID)IoCallDriver(protection->Extension->LowerDevice, irp);
        IoReleaseRemoveLock(&protection->Extension->RemoveLock, irp);
        return;
    }

    if (stack->MajorFunction == IRP_MJ_FLUSH_BUFFERS) {
        /* The engine flushes the overlay medium; the extents (pass-through data of the file system) are flushed on the device. */
        status = DmsfzStatusFromEngine(dmsfz_engine_flush(protection->Engine));
        if (NT_SUCCESS(status) && protection->Layout != NULL) {
            status = DmsfzRawFlush(protection->Extension->LowerDevice);
        }
    } else if (stack->MajorFunction == IRP_MJ_DEVICE_CONTROL) {
        status = DmsfzProcessTrim(protection, irp);
    } else {
        BOOLEAN isRead = stack->MajorFunction == IRP_MJ_READ;
        BOOLEAN usedEngine = FALSE;
        status = DmsfzProcessTransfer(protection, irp, isRead, &information, &usedEngine);
        if (isRead) {
            InterlockedIncrement64(&protection->ReadsServed);
        } else if (NT_SUCCESS(status)) {
            if (usedEngine) {
                InterlockedIncrement64(&protection->WritesRedirected);
            }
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

/*
 * Writes what the overlay cipher setup found to Parameters\Diagnostics\<instance id> (REG_SZ) and to the debugger, at PASSIVE_LEVEL from the
 * worker: the cipher mode in use (0 CNG XTS dispatch, 1 own XTS over AES-ECB dispatch, 2/3 CNG XTS ordinary provider) and every failed trial as
 * "mode,call,status" (calls: 1 open provider, 2 object length, 3 allocate, 4 random, 5 generate key, 6 set block length, 7 encrypt, 8 decrypt,
 * 9 round trip mismatch, 10 set chaining mode). Best effort: a failure to write is ignored.
 */
static VOID DmsfzReportCrypto(_In_ PDMSFZ_PROTECTION protection, _In_ NTSTATUS result)
{
    const DMSFZ_CRYPTO_REPORT *report = &protection->CryptoReport;
    WCHAR text[256];
    SIZE_T length;

    if (report->Failures == 0 && NT_SUCCESS(result)) {
        return;
    }
    (VOID)RtlStringCchPrintfW(text, RTL_NUMBER_OF(text), L"result 0x%08X; mode %u; failed trials %u:", (ULONG)result, report->Mode, report->Failures);
    for (ULONG i = 0; i < report->Failures && i < DMSFZ_CRYPTO_MAX_TRIALS; i++) {
        length = wcslen(text);
        (VOID)RtlStringCchPrintfW(text + length, RTL_NUMBER_OF(text) - length, L" [mode %u call %u status 0x%08X]", report->Trial[i].Mode,
            report->Trial[i].Call, (ULONG)report->Trial[i].Status);
    }
    DMSFZ_TRACE("overlay cipher: %ws\n", text);

    if (DmsfzDiagnosticsKeyPath.Buffer == NULL) {
        return;
    }
    OBJECT_ATTRIBUTES attributes;
    InitializeObjectAttributes(&attributes, &DmsfzDiagnosticsKeyPath, OBJ_KERNEL_HANDLE | OBJ_CASE_INSENSITIVE, NULL, NULL);
    HANDLE key = NULL;
    ULONG disposition = 0;
    if (NT_SUCCESS(ZwCreateKey(&key, KEY_SET_VALUE, &attributes, 0, NULL, REG_OPTION_NON_VOLATILE, &disposition))) {
        UNICODE_STRING name;
        RtlInitUnicodeString(&name, protection->Extension->InstanceId);
        (VOID)ZwSetValueKey(key, &name, 0, REG_SZ, text, (ULONG)((wcslen(text) + 1) * sizeof(WCHAR)));
        ZwClose(key);
    }
}

static VOID DmsfzApplyState(_Inout_ PDMSFZ_FILTER_EXTENSION extension, _In_ PDMSFZ_PROTECTION protection, _In_ NTSTATUS overlayStatus)
{
    if (NT_SUCCESS(overlayStatus) && protection->Frozen) {
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTED;
        extension->ProtectionError = STATUS_SUCCESS;
    } else if (!NT_SUCCESS(overlayStatus)) {
        /* Fail open: the volume works unprotected, and the status IOCTL reports why. */
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = overlayStatus;
        DMSFZ_TRACE("overlay could not be created (0x%08X): the volume passes through\n", (ULONG)overlayStatus);
    } else {
        extension->ProtectionState = DMSFZ_VOLUME_PASS_THROUGH;
        extension->ProtectionError = STATUS_SUCCESS;
    }
}

static NTSTATUS DmsfzCreateFrozen(_Inout_ PDMSFZ_PROTECTION protection, _In_ ULONG legacyOverlayMb);

/*
 * The deferred decision of a layout volume (runs on the volume's worker at PASSIVE_LEVEL). At IRP_MN_START_DEVICE a volume can still be
 * offline (it goes online with IOCTL_VOLUME_ONLINE later in the boot) and raw reads of the control extent fail; the boot commit and the
 * overlay medium open therefore wait until the volume answers. Until then every read, write and flush is held in the queue: nothing is
 * served before the frozen/thawed state is known and nothing can reach the baseline.
 *
 * One attempt reads both control slots. A slot that cannot be READ (as opposed to read and found invalid) means "not ready": nothing is
 * committed and the attempt is repeated (every second by the worker's timer, and for every held request). Held requests meanwhile fail with
 * STATUS_DEVICE_NOT_READY (the volume below would fail them too). Only after DMSFZ_MAX_DECISION_ATTEMPTS attempts triggered by real I/O
 * does the driver accept the read errors and apply the engine's fail-safe (frozen) with ControlStatus "read error". The commit (generation + 1)
 * and the countdown decrement happen exactly once per boot: this function decides once, and a volume that owns a control block cannot be
 * stopped, so IOCTL_VOLUME_OFFLINE / ONLINE cycles do not start another decision.
 */
static BOOLEAN DmsfzTryDecide(_Inout_ PDMSFZ_PROTECTION protection, _In_ BOOLEAN ioTriggered)
{
    dmsfz_file_ops controlFile;
    dmsfz_ctl_info info;
    dmsfz_ctl *ctl = NULL;

    if (InterlockedCompareExchange(&protection->Pending, 1, 1) == 0) {
        return TRUE;
    }

    RtlZeroMemory(&info, sizeof(info));
    DmsfzMediumFileOps(protection->ControlMedium, &controlFile);
    if (DMSFZ_FAILED(dmsfz_ctl_open(&protection->Platform, &controlFile, &ctl, &info))) {
        /* Allocation failure: try again later. */
        return FALSE;
    }

    ULONG diag = 0;
    if (info.slot_status[0] == DMSFZ_CTL_SLOT_READ_ERROR) {
        diag |= DMSFZ_VOLFLAG_CONTROL_READ_A_FAILED;
    }
    if (info.slot_status[1] == DMSFZ_CTL_SLOT_READ_ERROR) {
        diag |= DMSFZ_VOLFLAG_CONTROL_READ_B_FAILED;
    }
    if (diag != 0) {
        protection->DiagFlags = diag;
        InterlockedExchange(&protection->ControlNtStatus, (LONG)DmsfzMediumLastStatus(protection->ControlMedium));
        BOOLEAN accept = FALSE;
        if (ioTriggered) {
            protection->ReadFailures++;
            accept = protection->ReadFailures >= DMSFZ_MAX_DECISION_ATTEMPTS;
        }
        DMSFZ_TRACE("control block of %ws not readable (slots A/B read error %u/%u, status 0x%08X, attempt %u): %s\n",
            protection->Extension->InstanceId, (ULONG)((diag & DMSFZ_VOLFLAG_CONTROL_READ_A_FAILED) != 0), (ULONG)((diag & DMSFZ_VOLFLAG_CONTROL_READ_B_FAILED) != 0),
            (ULONG)protection->ControlNtStatus, protection->ReadFailures, accept ? "fail-safe default" : "will retry");
        if (!accept) {
            dmsfz_ctl_close(ctl);
            return FALSE;
        }
    }

    protection->Ctl = ctl;

    /* Read the state, commit generation + 1 (a write every boot) and apply the transition (decrementing a thaw countdown). */
    dmsfz_ctl_boot_result boot;
    RtlZeroMemory(&boot, sizeof(boot));
    dmsfz_status bootResult = dmsfz_ctl_boot(ctl, &boot);
    protection->Generation = boot.state.generation;
    BOOLEAN frozenSession = boot.session_mode != DMSFZ_SESSION_THAWED;
    if (frozenSession) {
        protection->SessionMode = DMSFZ_VOLSESSION_FROZEN;
    } else {
        protection->SessionMode = (boot.previous.mode == DMSFZ_CTL_MODE_THAWED_RESTARTS) ? DMSFZ_VOLSESSION_THAWED_COUNTING
                                                                                           : DMSFZ_VOLSESSION_THAWED;
    }

    protection->ControlStatus = DMSFZ_CONTROL_OK;
    if (info.source == DMSFZ_CTL_SOURCE_DEFAULT) {
        protection->Flags |= DMSFZ_VOLFLAG_CONTROL_FAILSAFE;
        protection->ControlStatus = (diag != 0) ? DMSFZ_CONTROL_READ_ERROR : DMSFZ_CONTROL_FAILSAFE_DEFAULT;
    }
    if (DMSFZ_FAILED(bootResult)) {
        /* The new state could not be written: a countdown is not trusted (the session degraded to frozen), the mode is unchanged. */
        diag |= DMSFZ_VOLFLAG_CONTROL_COMMIT_FAILED;
        InterlockedExchange(&protection->ControlNtStatus, (LONG)DmsfzMediumLastStatus(protection->ControlMedium));
        protection->ControlStatus = DMSFZ_CONTROL_READ_ERROR;
        DMSFZ_TRACE("control block commit failed (status 0x%08X)\n", (ULONG)protection->ControlNtStatus);
    }
    protection->DiagFlags = diag;

    NTSTATUS overlayStatus = STATUS_SUCCESS;
    if (frozenSession) {
        overlayStatus = DmsfzCreateFrozen(protection, 0);
    }
    DmsfzApplyState(protection->Extension, protection, overlayStatus);
    /* Frozen (and the engine) are set above: only now do requests stop being held. */
    InterlockedExchange(&protection->Pending, 0);
    return TRUE;
}

static VOID DmsfzFailHeldRequest(_In_ PDMSFZ_PROTECTION protection, _Inout_ PIRP irp)
{
    irp->IoStatus.Status = STATUS_DEVICE_NOT_READY;
    irp->IoStatus.Information = 0;
    IoCompleteRequest(irp, IO_NO_INCREMENT);
    IoReleaseRemoveLock(&protection->Extension->RemoveLock, irp);
}

static KSTART_ROUTINE DmsfzWorker;

static VOID DmsfzWorker(_In_ PVOID context)
{
    PDMSFZ_PROTECTION protection = (PDMSFZ_PROTECTION)context;

    for (;;) {
        LARGE_INTEGER retry;
        retry.QuadPart = -10000000LL; /* one second */
        BOOLEAN pending = InterlockedCompareExchange(&protection->Pending, 1, 1) != 0;
        NTSTATUS waitStatus = KeWaitForSingleObject(&protection->QueueEvent, Executive, KernelMode, FALSE, pending ? &retry : NULL);

        if (waitStatus == STATUS_TIMEOUT && pending) {
            /* No request needed it yet: decide as soon as the volume answers (not counted as an I/O-triggered failure). */
            (VOID)DmsfzTryDecide(protection, FALSE);
        }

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
            PIRP irp = CONTAINING_RECORD(entry, IRP, Tail.Overlay.ListEntry);
            if (!DmsfzTryDecide(protection, TRUE)) {
                DmsfzFailHeldRequest(protection, irp);
                continue;
            }
            DmsfzProcessRequest(protection, irp);
        }

        /* Stop is set only after the remove lock drained every queued request, so the queue is empty now. */
        if (InterlockedCompareExchange(&protection->Stop, 0, 0) != 0) {
            break;
        }
    }

    PsTerminateSystemThread(STATUS_SUCCESS);
}
/* ---- creation and teardown ------------------------------------------------------------------------------------------------------ */

static VOID DmsfzFreeProtection(_In_ __drv_freesMem(Mem) PDMSFZ_PROTECTION protection)
{
    if (protection->Engine != NULL) {
        /* Destroys the overlay backend too: for a disk overlay that wipes the key. */
        dmsfz_engine_destroy(protection->Engine);
    }
    if (protection->Ctl != NULL) {
        dmsfz_ctl_close(protection->Ctl);
    }
    if (protection->ControlMedium != NULL) {
        DmsfzMediumDestroy(protection->ControlMedium);
    }
    if (protection->OverlayMedium != NULL) {
        DmsfzMediumDestroy(protection->OverlayMedium);
    }
    if (protection->Layout != NULL) {
        ExFreePoolWithTag(protection->Layout, DMSFZ_PROTECTION_TAG);
    }
    DmsfzScratchPoolCleanup(&protection->Scratch);
    ExFreePoolWithTag(protection, DMSFZ_PROTECTION_TAG);
}

/* 16 bytes that identify the volume in the overlay header: a hash of its device instance id (identification, not a secret). */
static VOID DmsfzVolumeId(_In_ PCWSTR instanceId, _Out_writes_bytes_(16) PUCHAR volumeId)
{
    SIZE_T bytes = wcslen(instanceId) * sizeof(WCHAR);
    for (ULONG i = 0; i < 4; i++) {
        ULONG hash = dmsfz_crc32c_extend(0x9E3779B9u * (i + 1u), instanceId, bytes);
        for (ULONG b = 0; b < 4; b++) {
            volumeId[i * 4 + b] = (UCHAR)(hash >> (8 * b));
        }
    }
}

/* Creates the engine, its overlay and the worker for a session that is frozen. */
static NTSTATUS DmsfzCreateFrozen(_Inout_ PDMSFZ_PROTECTION protection, _In_ ULONG legacyOverlayMb)
{
    PDMSFZ_FILTER_EXTENSION extension = protection->Extension;
    dmsfz_overlay_backend backend;
    RtlZeroMemory(&backend, sizeof(backend));

    if (protection->OverlayType == DMSFZ_OVERLAY_TYPE_RAM) {
        ULONG overlayMb = (protection->Layout != NULL) ? protection->Layout->OverlayMb : legacyOverlayMb;
        overlayMb = max(DMSFZ_MIN_OVERLAY_MB, min(overlayMb, DmsfzOverlayMemoryCapMb()));

        dmsfz_ram_overlay_config ramConfig;
        RtlZeroMemory(&ramConfig, sizeof(ramConfig));
        ramConfig.capacity_bytes = (uint64_t)overlayMb * 1024u * 1024u;
        dmsfz_status result = dmsfz_overlay_ram_create(&protection->Platform, &ramConfig, &backend);
        if (DMSFZ_FAILED(result)) {
            return DmsfzStatusFromEngine(result);
        }
        if (protection->SystemVolume) {
            /* Reserve all of it now: a write to a frozen system volume must never have to allocate a chunk. */
            result = dmsfz_overlay_ram_preallocate(&backend);
            if (DMSFZ_FAILED(result)) {
                backend.destroy(backend.context);
                return DmsfzStatusFromEngine(result);
            }
        }
    } else {
        ULONG64 medium = DmsfzMediumSize(protection->OverlayMedium);
        if (medium < DMSFZ_DISK_HEADER_BYTES + DMSFZ_MIN_DISK_OVERLAY_BYTES) {
            return STATUS_INVALID_PARAMETER;
        }
        /* The layout's size is a budget; the medium also holds the header, so the usable slot area is what is left, in whole blocks. */
        ULONG64 capacity = min((ULONG64)protection->Layout->OverlayMb * 1024u * 1024u, medium - DMSFZ_DISK_HEADER_BYTES);
        capacity -= capacity % DMSFZ_ENGINE_BLOCK_BYTES;

        dmsfz_disk_overlay_config disk;
        RtlZeroMemory(&disk, sizeof(disk));
        DmsfzMediumFileOps(protection->OverlayMedium, &disk.file);
        disk.capacity_bytes = capacity;
        disk.block_size = DMSFZ_ENGINE_BLOCK_BYTES;
        disk.sector_size = protection->SectorSize;
        disk.volume_size_bytes = protection->VolumeBytes;
        DmsfzVolumeId(extension->InstanceId, disk.volume_id);
        disk.session_generation = protection->Generation;
        NTSTATUS random = DmsfzCryptoRandom(disk.boot_id, sizeof(disk.boot_id));
        if (!NT_SUCCESS(random)) {
            return random;
        }

        /* Always encrypted, whatever the layout's encrypt flag says: a disk overlay in clear is never created. */
        dmsfz_disk_overlay_info info;
        dmsfz_status result = dmsfz_overlay_disk_create(&protection->Platform, &disk, &backend, &info);
        if (DMSFZ_FAILED(result)) {
            return DmsfzStatusFromEngine(result);
        }
        /* The system volume may only use the dispatch-level (resident) modes 0 and 1; others may fall back to the ordinary provider. */
        NTSTATUS status = DmsfzCryptoWrapBackend(&protection->Platform, &backend, (BOOLEAN)!protection->SystemVolume, &protection->Diag,
            &protection->CryptoReport);
        DmsfzReportCrypto(protection, status);
        if (!NT_SUCCESS(status)) {
            backend.destroy(backend.context);
            return status;
        }
        protection->Flags |= DMSFZ_VOLFLAG_OVERLAY_ENCRYPTED;
        if (protection->CryptoReport.Mode == DMSFZ_CRYPTO_MODE_OWN_XTS_DISPATCH) {
            protection->Flags |= DMSFZ_VOLFLAG_CRYPTO_OWN_XTS;
        } else if (protection->CryptoReport.Mode >= DMSFZ_CRYPTO_MODE_CNG_XTS_PASSIVE) {
            protection->Flags |= DMSFZ_VOLFLAG_CRYPTO_PASSIVE_MODE;
        }
    }

    dmsfz_engine_config config;
    dmsfz_engine_config_init(&config);
    config.platform = protection->Platform;
    config.base.context = extension;
    config.base.read = DmsfzBaseRead;
    config.backend = backend;
    config.volume_size_bytes = protection->VolumeBytes;
    config.sector_size = protection->SectorSize;
    config.block_size = DMSFZ_ENGINE_BLOCK_BYTES;
    /* Trims drop overlay blocks (DMSFZ_ENGINE_FLAG_DISCARD_NOOP is not set), see DmsfzProcessTrim. */
    config.flags = 0;

    dmsfz_status result = dmsfz_engine_create(&config, &protection->Engine);
    if (DMSFZ_FAILED(result)) {
        /* On failure the caller still owns the backend. */
        backend.destroy(backend.context);
        protection->Flags &= ~DMSFZ_VOLFLAG_OVERLAY_ENCRYPTED;
        return DmsfzStatusFromEngine(result);
    }

    protection->Frozen = TRUE;
    return STATUS_SUCCESS;
}

static NTSTATUS DmsfzStartWorker(_Inout_ PDMSFZ_PROTECTION protection)
{
    HANDLE thread = NULL;
    OBJECT_ATTRIBUTES attributes;
    InitializeObjectAttributes(&attributes, NULL, OBJ_KERNEL_HANDLE, NULL, NULL);
    NTSTATUS status = PsCreateSystemThread(&thread, THREAD_ALL_ACCESS, &attributes, NULL, NULL, DmsfzWorker, protection);
    if (NT_SUCCESS(status)) {
        status = ObReferenceObjectByHandle(thread, THREAD_ALL_ACCESS, *PsThreadType, KernelMode, (PVOID *)&protection->Worker, NULL);
        if (!NT_SUCCESS(status)) {
            protection->Worker = NULL;
            /* Nothing was queued yet: stop the thread and wait for it through its handle. */
            InterlockedExchange(&protection->Stop, 1);
            KeSetEvent(&protection->QueueEvent, IO_NO_INCREMENT, FALSE);
            (VOID)ZwWaitForSingleObject(thread, FALSE, NULL);
        }
        ZwClose(thread);
    }
    return status;
}

/*
 * Common part of a volume with a valid layout or a legacy frozen volume: allocates the protection, opens and advances the control
 * block, and creates the overlay when the session is frozen. A failure to create the overlay still returns a protection (it owns the
 * control block, so the mode can be set and read) with Frozen FALSE, and reports the error in *overlayStatus.
 */
static NTSTATUS DmsfzCreateProtection(_In_ PDMSFZ_FILTER_EXTENSION extension, _In_opt_ __drv_freesMem(Mem) PDMSFZ_LAYOUT layout,
    _In_ ULONG legacyMb, _In_ ULONG64 volumeBytes, _In_ ULONG sectorSize, _Outptr_result_nullonfailure_ PDMSFZ_PROTECTION *result,
    _Out_ NTSTATUS *overlayStatus)
{
    *result = NULL;
    *overlayStatus = STATUS_SUCCESS;

    /* The protection takes over `layout`: on every failure it is freed here (or with the protection). */
    PDMSFZ_PROTECTION protection = (PDMSFZ_PROTECTION)ExAllocatePool2(POOL_FLAG_NON_PAGED, sizeof(*protection), DMSFZ_PROTECTION_TAG);
    if (protection == NULL) {
        if (layout != NULL) {
            ExFreePoolWithTag(layout, DMSFZ_PROTECTION_TAG);
        }
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    protection->Extension = extension;
    DmsfzDiagInitialize(&protection->Diag);
    protection->Layout = layout;
    protection->VolumeBytes = volumeBytes;
    protection->SectorSize = sectorSize;
    protection->SystemVolume = layout != NULL && (layout->Flags & DMSFZ_LAYOUT_FLAG_SYSTEM_VOLUME) != 0;
    protection->OverlayType = layout != NULL ? (layout->OverlayType == DMSFZ_LAYOUT_OVERLAY_DISK ? DMSFZ_OVERLAY_TYPE_DISK
                                                                                                 : DMSFZ_OVERLAY_TYPE_RAM)
                                             : DMSFZ_OVERLAY_TYPE_RAM;
    protection->ControlStatus = DMSFZ_CONTROL_NO_LAYOUT;
    KeInitializeSpinLock(&protection->QueueLock);
    InitializeListHead(&protection->Queue);
    KeInitializeEvent(&protection->QueueEvent, SynchronizationEvent, FALSE);
    if (layout != NULL) {
        protection->Flags |= DMSFZ_VOLFLAG_LAYOUT_PRESENT;
    }
    if (protection->SystemVolume) {
        protection->Flags |= DMSFZ_VOLFLAG_SYSTEM_VOLUME;
        if (DmsfzBootStart) {
            protection->Flags |= DMSFZ_VOLFLAG_BOOT_VOLUME;
        }
    }

    NTSTATUS status = DmsfzScratchPoolInitialize(&protection->Scratch, DMSFZ_ENGINE_BLOCK_BYTES);
    if (!NT_SUCCESS(status)) {
        DmsfzFreeProtection(protection);
        return status;
    }
    DmsfzKernelPlatformInit(&protection->Platform, &protection->Scratch);

    if (layout != NULL) {
        status = DmsfzMediumCreate(extension->LowerDevice, layout, DMSFZ_EXTENT_CONTROL, &protection->ControlMedium);
        if (NT_SUCCESS(status) && layout->OverlayType == DMSFZ_LAYOUT_OVERLAY_DISK) {
            status = DmsfzMediumCreate(extension->LowerDevice, layout, DMSFZ_EXTENT_OVERLAY, &protection->OverlayMedium);
            if (NT_SUCCESS(status)) {
                DmsfzMediumSetDiag(protection->OverlayMedium, &protection->Diag, TRUE);
            }
        }
        if (NT_SUCCESS(status)) {
            /* No I/O here: the control block and the overlay medium are read when the volume is online (DmsfzTryDecide, on the worker). */
            protection->Pending = 1;
            protection->ControlStatus = DMSFZ_CONTROL_OK;
            status = DmsfzStartWorker(protection);
        }
        if (!NT_SUCCESS(status)) {
            DmsfzFreeProtection(protection);
            return status;
        }
    } else {
        protection->SessionMode = DMSFZ_VOLSESSION_FROZEN;
        /* Legacy volume: no control block, a RAM overlay, decided at once. */
        *overlayStatus = DmsfzCreateFrozen(protection, legacyMb);
        if (NT_SUCCESS(*overlayStatus)) {
            *overlayStatus = DmsfzStartWorker(protection);
            if (!NT_SUCCESS(*overlayStatus)) {
                dmsfz_engine_destroy(protection->Engine);
                protection->Engine = NULL;
                protection->Frozen = FALSE;
            }
        }
    }    *result = protection;
    return STATUS_SUCCESS;
}

static NTSTATUS DmsfzQueryGeometry(_In_ PDMSFZ_FILTER_EXTENSION extension, _Out_ PULONG64 volumeBytes, _Out_ PULONG sectorSize)
{
    *volumeBytes = 0;
    *sectorSize = 0;

    GET_LENGTH_INFORMATION lengthInfo;
    RtlZeroMemory(&lengthInfo, sizeof(lengthInfo));
    NTSTATUS status = DmsfzSyncDeviceControl(extension->LowerDevice, IOCTL_DISK_GET_LENGTH_INFO, &lengthInfo, sizeof(lengthInfo));
    if (!NT_SUCCESS(status)) {
        return status;
    }

    DISK_GEOMETRY geometry;
    RtlZeroMemory(&geometry, sizeof(geometry));
    ULONG sector = 512;
    if (NT_SUCCESS(DmsfzSyncDeviceControl(extension->LowerDevice, IOCTL_DISK_GET_DRIVE_GEOMETRY, &geometry, sizeof(geometry))) &&
        geometry.BytesPerSector != 0) {
        sector = geometry.BytesPerSector;
    }
    if (sector != 512 && sector != 4096) {
        return STATUS_NOT_SUPPORTED;
    }

    ULONG64 bytes = (ULONG64)lengthInfo.Length.QuadPart;
    bytes -= bytes % sector;
    if (bytes == 0) {
        return STATUS_NOT_SUPPORTED;
    }
    *volumeBytes = bytes;
    *sectorSize = sector;
    return STATUS_SUCCESS;
}

static VOID DmsfzPublish(_Inout_ PDMSFZ_FILTER_EXTENSION extension, _In_ PDMSFZ_PROTECTION protection, _In_ NTSTATUS overlayStatus)
{
    DmsfzApplyState(extension, protection, overlayStatus);
    /* Published last: from here on the dispatch routines see this volume's protection. */
    InterlockedExchangePointer((PVOID volatile *)&extension->Protection, protection);
}
/* Not a leak: DmsfzCreateProtection takes over layout and stores it in the protection, which DmsfzProtectionStop frees. */
#pragma warning(push)
#pragma warning(disable: 28197)
static VOID DmsfzStartWithLayout(_Inout_ PDMSFZ_FILTER_EXTENSION extension, _In_reads_bytes_(blobLength) const UCHAR *blob,
    _In_ ULONG blobLength, _In_ ULONG valueType)
{
    ULONG64 volumeBytes = 0;
    ULONG sectorSize = 0;

    extension->StartFlags |= DMSFZ_VOLFLAG_LAYOUT_PRESENT;
    NTSTATUS status = DmsfzQueryGeometry(extension, &volumeBytes, &sectorSize);
    if (!NT_SUCCESS(status)) {
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = status;
        return;
    }

    PDMSFZ_LAYOUT layout = (PDMSFZ_LAYOUT)ExAllocatePool2(POOL_FLAG_NON_PAGED, sizeof(*layout), DMSFZ_PROTECTION_TAG);
    if (layout == NULL) {
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = STATUS_INSUFFICIENT_RESOURCES;
        return;
    }
    DMSFZ_LAYOUT_RESULT parsed = (valueType == REG_BINARY)
        ? DmsfzLayoutParse(blob, blobLength, volumeBytes, sectorSize, layout)
        : DMSFZ_LAYOUT_BAD_SIZE;
    if (parsed != DMSFZ_LAYOUT_OK) {
        /* An invalid layout is never partly used: the volume passes through and says so. */
        ExFreePoolWithTag(layout, DMSFZ_PROTECTION_TAG);
        extension->StartFlags |= DMSFZ_VOLFLAG_LAYOUT_INVALID;
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = STATUS_INVALID_PARAMETER;
        DMSFZ_TRACE("layout of %ws rejected: %s\n", extension->InstanceId, DmsfzLayoutResultName(parsed));
        return;
    }

    PDMSFZ_PROTECTION protection = NULL;
    NTSTATUS overlayStatus = STATUS_SUCCESS;
    status = DmsfzCreateProtection(extension, layout, 0, volumeBytes, sectorSize, &protection, &overlayStatus);
    if (!NT_SUCCESS(status)) {
        /* The layout went with the protection. */
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = status;
        return;
    }
    DmsfzPublish(extension, protection, overlayStatus);
}

#pragma warning(pop)

static VOID DmsfzStartLegacy(_Inout_ PDMSFZ_FILTER_EXTENSION extension)
{
    ULONG type = 0;
    PVOID base = NULL;
    PUCHAR data = NULL;
    ULONG length = 0;

    NTSTATUS status = DmsfzQueryParameter(&DmsfzVolumesKeyPath, extension->InstanceId, &type, &base, &data, &length);
    if (status == STATUS_OBJECT_NAME_NOT_FOUND) {
        extension->ProtectionState = DMSFZ_VOLUME_PASS_THROUGH;
        extension->ProtectionError = STATUS_SUCCESS;
        return;
    }
    if (!NT_SUCCESS(status)) {
        /* Configured but not usable: never silently left unprotected. */
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = status;
        return;
    }
    ULONG overlayMb = 0;
    BOOLEAN valid = (type == REG_DWORD && length == sizeof(ULONG));
    if (valid) {
        RtlCopyMemory(&overlayMb, data, sizeof(overlayMb));
    }
    ExFreePoolWithTag(base, DMSFZ_REGISTRY_TAG);
    if (!valid) {
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = STATUS_INVALID_PARAMETER;
        return;
    }
    if (overlayMb == 0) {
        extension->ProtectionState = DMSFZ_VOLUME_PASS_THROUGH;
        extension->ProtectionError = STATUS_SUCCESS;
        return;
    }

    ULONG64 volumeBytes = 0;
    ULONG sectorSize = 0;
    status = DmsfzQueryGeometry(extension, &volumeBytes, &sectorSize);
    if (!NT_SUCCESS(status)) {
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = status;
        return;
    }

    PDMSFZ_PROTECTION protection = NULL;
    NTSTATUS overlayStatus = STATUS_SUCCESS;
    status = DmsfzCreateProtection(extension, NULL, overlayMb, volumeBytes, sectorSize, &protection, &overlayStatus);
    if (!NT_SUCCESS(status)) {
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = status;
        return;
    }
    if (!NT_SUCCESS(overlayStatus)) {
        /* Legacy volumes have no control block to keep: nothing to own without an overlay. */
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = overlayStatus;
        DmsfzFreeProtection(protection);
        return;
    }
    DmsfzPublish(extension, protection, STATUS_SUCCESS);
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

    ULONG valueType = 0;
    PVOID base = NULL;
    PUCHAR blob = NULL;
    ULONG blobLength = 0;
    status = DmsfzQueryParameter(&DmsfzLayoutKeyPath, extension->InstanceId, &valueType, &base, &blob, &blobLength);
    if (NT_SUCCESS(status)) {
        DmsfzStartWithLayout(extension, blob, blobLength, valueType);
        ExFreePoolWithTag(base, DMSFZ_REGISTRY_TAG);
        return;
    }
    if (status != STATUS_OBJECT_NAME_NOT_FOUND) {
        extension->StartFlags |= DMSFZ_VOLFLAG_LAYOUT_PRESENT;
        extension->ProtectionState = DMSFZ_VOLUME_PROTECTION_FAILED;
        extension->ProtectionError = status;
        return;
    }
    DmsfzStartLegacy(extension);
}

VOID DmsfzProtectionStop(_Inout_ PDMSFZ_FILTER_EXTENSION extension)
{
    PDMSFZ_PROTECTION protection = (PDMSFZ_PROTECTION)InterlockedExchangePointer((PVOID volatile *)&extension->Protection, NULL);
    if (protection == NULL) {
        return;
    }

    if (protection->Worker != NULL) {
        InterlockedExchange(&protection->Stop, 1);
        KeSetEvent(&protection->QueueEvent, IO_NO_INCREMENT, FALSE);
        (VOID)KeWaitForSingleObject(protection->Worker, Executive, KernelMode, FALSE, NULL);
        ObDereferenceObject(protection->Worker);
    }

    /* The overlay, and with it every change made while the volume was frozen, is discarded here. */
    DmsfzFreeProtection(protection);
}

/* ---- the data path (dispatch level safe) ---------------------------------------------------------------------------------------- */

static NTSTATUS DmsfzProtectionQueue(_In_ PDMSFZ_PROTECTION protection, _Inout_ PIRP irp)
{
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

NTSTATUS DmsfzProtectionDispatch(_In_ PDMSFZ_FILTER_EXTENSION extension, _Inout_ PIRP irp)
{
    PDMSFZ_PROTECTION protection = extension->Protection;
    PIO_STACK_LOCATION stack = IoGetCurrentIrpStackLocation(irp);

    /* Undecided: hold everything (the worker decides first, then answers or forwards it). */
    if (InterlockedCompareExchange(&protection->Pending, 1, 1) == 0 && stack->MajorFunction != IRP_MJ_FLUSH_BUFFERS && protection->Layout != NULL) {
        BOOLEAN isRead = stack->MajorFunction == IRP_MJ_READ;
        ULONG length = isRead ? stack->Parameters.Read.Length : stack->Parameters.Write.Length;
        ULONG64 offset = (ULONG64)(isRead ? stack->Parameters.Read.ByteOffset.QuadPart : stack->Parameters.Write.ByteOffset.QuadPart);

        if (length != 0 && DmsfzLayoutClassify(protection->Layout, offset, length) == DMSFZ_RANGE_ALL_PASS) {
            /* Entirely inside the extents: down unchanged, in the caller's context, also for paging I/O. */
            if (!isRead) {
                InterlockedIncrement64(&protection->PassThroughWrites);
            }
            return DmsfzSendDownLocked(extension, irp);
        }
    }
    /* Everything else, including the mixed requests that the worker splits at the extent boundaries. */
    return DmsfzProtectionQueue(protection, irp);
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

DMSFZ_IOCTL_ACTION DmsfzProtectionFilterIoctl(_In_ PDMSFZ_FILTER_EXTENSION extension, _Inout_ PIRP irp, _Out_ NTSTATUS *status)
{
    PIO_STACK_LOCATION stack = IoGetCurrentIrpStackLocation(irp);
    ULONG code = stack->Parameters.DeviceIoControl.IoControlCode;

    *status = STATUS_SUCCESS;

    if (code == IOCTL_STORAGE_MANAGE_DATA_SET_ATTRIBUTES) {
        ULONG inputLength = stack->Parameters.DeviceIoControl.InputBufferLength;
        if (inputLength < sizeof(DEVICE_MANAGE_DATA_SET_ATTRIBUTES)) {
            *status = STATUS_INVALID_PARAMETER;
        } else {
            PDEVICE_MANAGE_DATA_SET_ATTRIBUTES attributes = (PDEVICE_MANAGE_DATA_SET_ATTRIBUTES)irp->AssociatedIrp.SystemBuffer;
            DEVICE_DATA_MANAGEMENT_SET_ACTION action = attributes->Action;
            if ((action & DeviceDsmActionFlag_NonDestructive) != 0) {
                /* A non-destructive action (a query) may go down (Microsoft: forward non-destructive, fail the others). */
                return DmsfzIoctlPass;
            }
            if (action != DeviceDsmAction_Trim) {
                /* Offload write, copy offload, scrub and every other destructive action: refused, so the system falls back to writes. */
                *status = STATUS_INVALID_DEVICE_REQUEST;
            } else {
                ULONG offset = attributes->DataSetRangesOffset;
                ULONG rangesLength = attributes->DataSetRangesLength;
                if (offset > inputLength || rangesLength > inputLength - offset || (rangesLength % sizeof(DEVICE_DATA_SET_RANGE)) != 0) {
                    *status = STATUS_INVALID_PARAMETER;
                } else {
                    /* The engine's locks need PASSIVE_LEVEL and an IOCTL can arrive at APC_LEVEL: the worker discards. */
                    (VOID)DmsfzProtectionQueue(extension->Protection, irp);
                    *status = STATUS_PENDING;
                    return DmsfzIoctlQueued;
                }
            }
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
        return DmsfzIoctlPass;
    }

    irp->IoStatus.Status = *status;
    irp->IoStatus.Information = 0;
    IoCompleteRequest(irp, IO_NO_INCREMENT);
    return DmsfzIoctlCompleted;
}

/* ---- status and control block --------------------------------------------------------------------------------------------------- */

VOID DmsfzProtectionFillStatus(_In_ PDMSFZ_FILTER_EXTENSION extension, _Out_ DMSFZ_VOLUME_STATUS *status)
{
    RtlZeroMemory(status, sizeof(*status));
    (VOID)RtlStringCchCopyW(status->InstanceId, DMSFZ_INSTANCE_ID_CHARS, extension->InstanceId);
    status->State = extension->ProtectionState;
    status->LastError = extension->ProtectionError;
    status->Flags = extension->StartFlags;
    status->ControlStatus = DMSFZ_CONTROL_NO_LAYOUT;

    PDMSFZ_PROTECTION protection = extension->Protection;
    if (protection == NULL) {
        return;
    }

    status->Flags |= protection->Flags | protection->DiagFlags;
    if (InterlockedCompareExchange(&protection->Pending, 1, 1) != 0) {
        status->Flags |= DMSFZ_VOLFLAG_DECISION_PENDING;
    }
    if (protection->DiagFlags != 0 && status->LastError == 0) {
        status->LastError = protection->ControlNtStatus;
    }
    for (ULONG step = 0; step < DMSFZ_STEP_COUNT; step++) {
        if (InterlockedCompareExchange(&protection->Diag.Counts[step], 0, 0) != 0) {
            status->Flags |= (DMSFZ_VOLFLAG_IO_ENCRYPT_FAILED << step);
        }
    }
    if (status->LastError == 0 && (protection->Flags & (DMSFZ_VOLFLAG_CRYPTO_PASSIVE_MODE | DMSFZ_VOLFLAG_CRYPTO_OWN_XTS)) != 0) {
        /* A fallback cipher is running: the status of the first failed (preferred) mode is the cause the lab wants to see. */
        status->LastError = protection->CryptoReport.Trial[0].Status;
    }
    if (status->LastError == 0 && protection->Diag.FirstStep >= 0) {
        status->LastError = protection->Diag.FirstStatus;
    }
    status->SectorSize = protection->SectorSize;
    status->VolumeBytes = protection->VolumeBytes;
    status->OverlayType = protection->OverlayType;
    status->SessionMode = protection->SessionMode;
    status->ControlStatus = (protection->DiagFlags != 0 && protection->Pending) ? DMSFZ_CONTROL_READ_ERROR : protection->ControlStatus;
    status->Generation = protection->Generation;
    if (protection->Layout != NULL) {
        status->PassThroughBytes = protection->Layout->PassThroughBytes;
    }
    status->WritesRedirected = (ULONG64)InterlockedCompareExchange64(&protection->WritesRedirected, 0, 0);
    status->WritesFailed = (ULONG64)InterlockedCompareExchange64(&protection->WritesFailed, 0, 0);
    status->ReadsServed = (ULONG64)InterlockedCompareExchange64(&protection->ReadsServed, 0, 0);
    status->PassThroughWrites = (ULONG64)InterlockedCompareExchange64(&protection->PassThroughWrites, 0, 0);

    if (protection->Ctl != NULL) {
        dmsfz_ctl_state state;
        dmsfz_ctl_get(protection->Ctl, &state, NULL);
        status->NextMode = state.mode;
        status->ThawRestartsRemaining = state.thaw_restarts_remaining;
    }
    if (protection->Engine != NULL) {
        dmsfz_overlay_status overlay;
        dmsfz_engine_get_overlay_status(protection->Engine, &overlay);
        status->Level = overlay.level;
        status->OverlayMaxBytes = overlay.max_bytes;
        status->OverlayUsedBytes = overlay.used_bytes;
    }
}

/* Called with the control lock held and the remove lock acquired (DmsFreezeFlt.c), at PASSIVE_LEVEL. */
NTSTATUS DmsfzProtectionSetNextState(_In_ PDMSFZ_FILTER_EXTENSION extension, _In_ ULONG mode, _In_ ULONG thawRestarts, _In_ ULONG flags)
{
    PDMSFZ_PROTECTION protection = extension->Protection;
    if (protection == NULL) {
        return STATUS_INVALID_DEVICE_STATE;
    }
    if (InterlockedCompareExchange(&protection->Pending, 1, 1) != 0) {
        /* The control block has not been read yet (volume offline or not touched yet): nothing to change. */
        return STATUS_DEVICE_NOT_READY;
    }
    if (protection->Ctl == NULL) {
        return STATUS_INVALID_DEVICE_STATE;
    }

    dmsfz_ctl_state next;
    dmsfz_ctl_get(protection->Ctl, &next, NULL);
    next.mode = mode;
    next.thaw_restarts_remaining = (mode == DMSFZ_CTL_MODE_THAWED_RESTARTS) ? thawRestarts : 0;
    next.flags = flags;
    /* The generation stays: it belongs to this boot and the next boot's transition increments it. */
    dmsfz_status result = dmsfz_ctl_commit(protection->Ctl, &next);
    if (DMSFZ_FAILED(result)) {
        /* The outcome of a failed commit is unknown: re-read the medium so the status shows what is really committed. */
        (VOID)dmsfz_ctl_reload(protection->Ctl, NULL);
        return DmsfzStatusFromEngine(result);
    }
    return STATUS_SUCCESS;
}
