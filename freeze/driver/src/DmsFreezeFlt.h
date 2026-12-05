/*
 * DMS Freeze volume filter, Phase 6 (protocol 3: system volume, disk overlay with per-boot encryption, pass-through extents, control block).
 *
 * A WDM upper filter for volume device objects. An unconfigured volume passes every request down unchanged. A configured volume is
 * frozen while it runs: every write goes into an overlay (RAM, or an encrypted raw extent of the volume itself), reads return the overlay
 * view, and the overlay is discarded when the volume stops, so the volume comes back unchanged at every restart. The design and the
 * reasons for every rule are in freeze/docs/DRIVER_DESIGN.md (sections 4 to 8, 12, 14a, 16) and freeze/docs/PHASE6_DESIGN.md.
 *
 * Configuration (HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters, read when a volume starts; the value name is the
 * volume's device instance id):
 *   Layout\<id>   REG_BINARY  the layout blob (PHASE6_DESIGN.md section 3): pass-through extents, control extent, overlay. The control
 *                 block decides frozen or thawed for each boot.
 *   Volumes\<id>  REG_DWORD   legacy protocol 2: overlay size in MiB of a RAM overlay, always frozen. Used only without a Layout value.
 */
#ifndef DMS_FREEZE_FLT_H
#define DMS_FREEZE_FLT_H

#ifdef DMSFZ_HOST_TEST
/* User-mode test build (driver\tests\test_overlay_io.c): the portable parts of the driver compiled against a shim of the kernel APIs. */
#include "../tests/kshim.h"
#else
#include <ntddk.h>
#include <wdmsec.h>
#endif

#include "../include/DmsFreezeFltIoctl.h"
#include "../../storage-engine/include/dmsfz_engine.h"
#include "../../storage-engine/include/dmsfz_ctl.h"
#include "DmsFreezeFltLayout.h"

#define DMSFZ_POOL_TAG 'zFmD'
#define DMSFZ_DRIVER_VERSION L"0.3.4-phase6"

#define DMSFZ_CONTROL_DEVICE_NAME L"\\Device\\DmsFreezeFltCtl"
#define DMSFZ_CONTROL_LINK_NAME L"\\DosDevices\\Global\\DmsFreezeFlt"

/* Only SYSTEM and the Administrators group may open the control device (DRIVER_DESIGN.md section 6). */
#define DMSFZ_CONTROL_SDDL L"D:P(A;;GA;;;SY)(A;;GA;;;BA)"

/* Accepted RAM overlay sizes; a configured value outside the range is clamped. */
#define DMSFZ_MIN_OVERLAY_MB 16u
#define DMSFZ_MAX_OVERLAY_MB 16384u

#ifndef DMSFZ_HOST_TEST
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
    /*
     * Set when the volume has a valid layout (frozen or thawed this session: it owns the control block) or is frozen by the legacy
     * configuration; NULL otherwise. Protection->Frozen says whether requests are redirected.
     */
    PDMSFZ_PROTECTION Protection;
    ULONG ProtectionState;                        /* DMSFZ_VOLUME_* */
    NTSTATUS ProtectionError;
    ULONG StartFlags;                             /* DMSFZ_VOLFLAG_* known without a Protection (layout present or invalid) */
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

/* DmsFreezeFlt.c: sends the request down exactly as it arrived, then releases the remove lock the caller holds. */
NTSTATUS DmsfzSendDownLocked(_In_ PDMSFZ_FILTER_EXTENSION extension, _In_ PIRP irp);

/*
 * DmsFreezeFltPlatform.c: the engine's platform shim. The context is an optional pool of two preallocated scratch buffers that the
 * engine's write path (read-modify-write images) uses instead of allocating, so a frozen system volume's writes do not allocate
 * for them.
 */
typedef struct _DMSFZ_SCRATCH_POOL {
    ULONG BufferBytes;
    PUCHAR Buffer[2];
    volatile LONG Busy[2];
} DMSFZ_SCRATCH_POOL, *PDMSFZ_SCRATCH_POOL;

NTSTATUS DmsfzScratchPoolInitialize(_Out_ PDMSFZ_SCRATCH_POOL pool, _In_ ULONG bufferBytes);
VOID DmsfzScratchPoolCleanup(_Inout_ PDMSFZ_SCRATCH_POOL pool);
VOID DmsfzKernelPlatformInit(_Out_ dmsfz_platform *platform, _In_opt_ PDMSFZ_SCRATCH_POOL scratchPool);

#endif /* DMSFZ_HOST_TEST */

/*
 * Per-volume diagnostics of the overlay I/O chain: the first failing step and its NTSTATUS (shown in LastError of the status structure) and a
 * counter per step (shown as flags), so a failing overlay write is attributable without a debugger.
 */
#define DMSFZ_STEP_ENCRYPT 0u       /* BCryptEncrypt (or the self-test of it) */
#define DMSFZ_STEP_DECRYPT 1u       /* BCryptDecrypt */
#define DMSFZ_STEP_RAW_WRITE 2u     /* write to the device below, overlay medium */
#define DMSFZ_STEP_RAW_READ 3u      /* read from the device below, overlay medium */
#define DMSFZ_STEP_RAW_FLUSH 4u     /* flush of the device below */
#define DMSFZ_STEP_PARAMETER 5u     /* a request the encrypting backend refused (alignment, size) */
#define DMSFZ_STEP_ENGINE_WRITE 6u  /* the engine failed a write (slot allocation, overlay full, ...); Status is the NTSTATUS it mapped to */
#define DMSFZ_STEP_COUNT 7u

typedef struct _DMSFZ_IO_DIAG {
    volatile LONG FirstStep;        /* DMSFZ_STEP_* of the first failure, -1 if none */
    volatile LONG FirstStatus;      /* its NTSTATUS */
    volatile LONG FirstEngineCode;  /* engine status (dmsfz_status) when the first failure was an engine write, else 0 */
    volatile LONG Counts[DMSFZ_STEP_COUNT];
} DMSFZ_IO_DIAG, *PDMSFZ_IO_DIAG;

VOID DmsfzDiagInitialize(_Out_ PDMSFZ_IO_DIAG diag);
VOID DmsfzDiagRecord(_In_opt_ PDMSFZ_IO_DIAG diag, _In_ ULONG step, _In_ NTSTATUS status);

/* DmsFreezeFltRaw.c (kernel) or the test's fake device: I/O to the device below the filter (never through the filter itself). */

/* DmsFreezeFltIo.c: the raw-extent medium (portable; the device below is reached through DmsfzRawTransfer / DmsfzRawFlush). */
typedef struct _DMSFZ_MEDIUM DMSFZ_MEDIUM, *PDMSFZ_MEDIUM;

NTSTATUS DmsfzRawTransfer(_In_ PDEVICE_OBJECT lower, _In_ UCHAR majorFunction, _In_ ULONG64 offset,
    _Inout_updates_bytes_opt_(length) PVOID buffer, _In_ ULONG64 length);
NTSTATUS DmsfzRawFlush(_In_ PDEVICE_OBJECT lower);
NTSTATUS DmsfzSyncDeviceControl(_In_ PDEVICE_OBJECT device, _In_ ULONG code, _Out_writes_bytes_(outputLength) PVOID output,
    _In_ ULONG outputLength);
/* One logical medium over the layout's extents of `kind` (overlay: in blob order). */
NTSTATUS DmsfzMediumCreate(_In_ PDEVICE_OBJECT lower, _In_ const DMSFZ_LAYOUT *layout, _In_ ULONG kind,
    _Outptr_ PDMSFZ_MEDIUM *medium);
VOID DmsfzMediumDestroy(_In_ __drv_freesMem(Mem) PDMSFZ_MEDIUM medium);
ULONG64 DmsfzMediumSize(_In_ PDMSFZ_MEDIUM medium);
NTSTATUS DmsfzMediumLastStatus(_In_ PDMSFZ_MEDIUM medium);
VOID DmsfzMediumSetDiag(_In_ PDMSFZ_MEDIUM medium, _In_opt_ PDMSFZ_IO_DIAG diag, _In_ BOOLEAN isOverlay);
VOID DmsfzMediumFileOps(_In_ PDMSFZ_MEDIUM medium, _Out_ dmsfz_file_ops *ops);

/* DmsFreezeFltCrypto.c: the per-boot key of the disk overlay (AES-256-XTS through CNG, non-paged only). */
NTSTATUS DmsfzCryptoRandom(_Out_writes_bytes_(length) PVOID buffer, _In_ ULONG length);
/* Wraps `backend` (a disk overlay backend) so that everything it stores is encrypted; on success `backend` is the wrapper, which owns
 * the inner backend, the key and the buffers and releases them in its destroy callback. On failure `backend` is untouched. */
/* The cipher modes the wrapper tries, in this order (it keeps the first whose self-test round-trips). Modes 2 and 3 are refused for the system volume. */
#define DMSFZ_CRYPTO_MODE_CNG_XTS_DISPATCH 0u   /* CNG "XTS-AES" with BCRYPT_PROV_DISPATCH */
#define DMSFZ_CRYPTO_MODE_OWN_XTS_DISPATCH 1u   /* the XTS construction of IEEE 1619 in DmsFreezeFltXts.c over CNG "AES" in ECB mode with BCRYPT_PROV_DISPATCH */
#define DMSFZ_CRYPTO_MODE_CNG_XTS_PASSIVE 2u    /* CNG "XTS-AES", ordinary (pageable) provider */
#define DMSFZ_CRYPTO_MODE_CNG_XTS_PASSIVE_WHOLE 3u /* the same with one call per request */

/* The CNG call (or check) that failed in a trial, for diagnostics. */
#define DMSFZ_CALL_OPEN_PROVIDER 1u
#define DMSFZ_CALL_OBJECT_LENGTH 2u
#define DMSFZ_CALL_ALLOCATE 3u
#define DMSFZ_CALL_RANDOM 4u
#define DMSFZ_CALL_GENERATE_KEY 5u
#define DMSFZ_CALL_SET_BLOCK_LENGTH 6u
#define DMSFZ_CALL_ENCRYPT 7u
#define DMSFZ_CALL_DECRYPT 8u
#define DMSFZ_CALL_COMPARE 9u                   /* the self-test round trip did not return the plaintext */
#define DMSFZ_CALL_SET_CHAIN_MODE 10u

#define DMSFZ_CRYPTO_MAX_TRIALS 4u

typedef struct _DMSFZ_CRYPTO_REPORT {
    ULONG Mode;                                 /* the mode in use (valid when the wrap succeeded) */
    ULONG Failures;                             /* trials that failed before it (or all of them, when the wrap failed) */
    struct {
        ULONG Mode;
        ULONG Call;                             /* DMSFZ_CALL_* */
        LONG Status;                            /* NTSTATUS */
    } Trial[DMSFZ_CRYPTO_MAX_TRIALS];
} DMSFZ_CRYPTO_REPORT, *PDMSFZ_CRYPTO_REPORT;

NTSTATUS DmsfzCryptoWrapBackend(_In_ const dmsfz_platform *platform, _Inout_ dmsfz_overlay_backend *backend, _In_ BOOLEAN allowPassiveFallback,
    _In_opt_ PDMSFZ_IO_DIAG diag, _Out_ PDMSFZ_CRYPTO_REPORT report);

/* DmsFreezeFltXts.c: XTS (IEEE 1619, no ciphertext stealing: units are whole 16-byte blocks) over CNG AES-ECB. Portable. */
typedef struct _DMSFZ_XTS DMSFZ_XTS, *PDMSFZ_XTS;
/* `key` is key1 || key2, `halfBytes` (16 or 32) each; unitBytes a multiple of 16, at most 512. */
NTSTATUS DmsfzXtsOpen(_Outptr_ PDMSFZ_XTS *xts, _In_reads_bytes_(2 * halfBytes) const UCHAR *key, _In_ ULONG halfBytes, _In_ ULONG unitBytes,
    _In_ ULONG providerFlags, _In_ ULONG cryptFlags, _Out_ PULONG failedCall);
/* length is a multiple of the unit size; `unit` is the number of the first unit; in place when input == output. */
NTSTATUS DmsfzXtsCrypt(_In_ PDMSFZ_XTS xts, _In_ BOOLEAN encrypt, _In_ ULONG64 unit, _In_reads_bytes_(length) const UCHAR *input,
    _Out_writes_bytes_(length) PUCHAR output, _In_ ULONG length, _Out_ PULONG failedCall);
VOID DmsfzXtsClose(_In_ __drv_freesMem(Mem) PDMSFZ_XTS xts);

#ifndef DMSFZ_HOST_TEST
/* DmsFreezeFltProtect.c. All but the dispatch helpers run at PASSIVE_LEVEL. */
typedef enum _DMSFZ_IOCTL_ACTION {
    DmsfzIoctlPass = 0,      /* not ours: send it down */
    DmsfzIoctlCompleted = 1, /* completed here with *status */
    DmsfzIoctlQueued = 2     /* queued to the worker (STATUS_PENDING) */
} DMSFZ_IOCTL_ACTION;

NTSTATUS DmsfzProtectionInitialize(_In_ PUNICODE_STRING registryPath);
VOID DmsfzProtectionCleanup(VOID);
VOID DmsfzProtectionStart(_Inout_ PDMSFZ_FILTER_EXTENSION extension);
VOID DmsfzProtectionStop(_Inout_ PDMSFZ_FILTER_EXTENSION extension);
BOOLEAN DmsfzProtectionIsFrozen(_In_opt_ PDMSFZ_PROTECTION protection);
/* TRUE while requests are held or redirected: the session is frozen, or the frozen/thawed decision has not been made yet. */
BOOLEAN DmsfzProtectionHoldsIo(_In_opt_ PDMSFZ_PROTECTION protection);
/* Dispatch level safe. The caller holds the remove lock; the request is forwarded (all inside pass-through extents) or queued. */
NTSTATUS DmsfzProtectionDispatch(_In_ PDMSFZ_FILTER_EXTENSION extension, _Inout_ PIRP irp);
DMSFZ_IOCTL_ACTION DmsfzProtectionFilterIoctl(_In_ PDMSFZ_FILTER_EXTENSION extension, _Inout_ PIRP irp, _Out_ NTSTATUS *status);
VOID DmsfzProtectionFillStatus(_In_ PDMSFZ_FILTER_EXTENSION extension, _Out_ DMSFZ_VOLUME_STATUS *status);
NTSTATUS DmsfzProtectionSetNextState(_In_ PDMSFZ_FILTER_EXTENSION extension, _In_ ULONG mode, _In_ ULONG thawRestarts, _In_ ULONG flags);

#endif /* DMSFZ_HOST_TEST */

#endif /* DMS_FREEZE_FLT_H */
