/*
 * DMS Freeze volume filter: the kernel implementation of the storage engine's platform shim (dmsfz_types.h).
 *
 * The engine is called only from the per-volume worker thread at PASSIVE_LEVEL (DmsFreezeFltProtect.c), so every lock may be held
 * across the synchronous base-volume reads the engine makes. Both lock kinds are ERESOURCEs: the reader/writer stripes need shared
 * access, and the short allocator lock does not need anything faster at this request rate. Everything here is nonpaged code and
 * data (this driver has no pageable section), which the frozen system volume's write path requires.
 */
#include "DmsFreezeFlt.h"

#define DMSFZ_LOCK_TAG 'lZFD'

#define DMSFZ_SCRATCH_POOL_TAG 'sZFD'

NTSTATUS DmsfzScratchPoolInitialize(_Out_ PDMSFZ_SCRATCH_POOL pool, _In_ ULONG bufferBytes)
{
    RtlZeroMemory(pool, sizeof(*pool));
    pool->BufferBytes = bufferBytes;
    for (ULONG i = 0; i < 2; i++) {
        pool->Buffer[i] = (PUCHAR)ExAllocatePool2(POOL_FLAG_NON_PAGED, bufferBytes, DMSFZ_SCRATCH_POOL_TAG);
        if (pool->Buffer[i] == NULL) {
            DmsfzScratchPoolCleanup(pool);
            return STATUS_INSUFFICIENT_RESOURCES;
        }
    }
    return STATUS_SUCCESS;
}

VOID DmsfzScratchPoolCleanup(_Inout_ PDMSFZ_SCRATCH_POOL pool)
{
    for (ULONG i = 0; i < 2; i++) {
        if (pool->Buffer[i] != NULL) {
            ExFreePoolWithTag(pool->Buffer[i], DMSFZ_SCRATCH_POOL_TAG);
            pool->Buffer[i] = NULL;
        }
    }
}

/*
 * Nonpaged, no-execute and zeroed. The engine never relies on the zeroing. The engine's read-modify-write images (tag
 * DMSFZ_TAG_SCRATCH, one block each, at most two per request) come from the volume's preallocated pair while one is free; everything
 * else is nonpaged pool, which is never paged out and fails (rather than waits for paging I/O) when memory is exhausted.
 */
static void *DmsfzkAlloc(void *context, size_t size, uint32_t tag)
{
    PDMSFZ_SCRATCH_POOL pool = (PDMSFZ_SCRATCH_POOL)context;

    if (pool != NULL && tag == DMSFZ_TAG_SCRATCH && size == pool->BufferBytes) {
        for (ULONG i = 0; i < 2; i++) {
            if (InterlockedCompareExchange(&pool->Busy[i], 1, 0) == 0) {
                return pool->Buffer[i];
            }
        }
    }
    return ExAllocatePool2(POOL_FLAG_NON_PAGED, size, tag);
}

static void DmsfzkFree(void *context, void *ptr, size_t size, uint32_t tag)
{
    PDMSFZ_SCRATCH_POOL pool = (PDMSFZ_SCRATCH_POOL)context;
    UNREFERENCED_PARAMETER(size);

    if (ptr == NULL) {
        return;
    }
    if (pool != NULL && tag == DMSFZ_TAG_SCRATCH) {
        for (ULONG i = 0; i < 2; i++) {
            if (ptr == pool->Buffer[i]) {
                InterlockedExchange(&pool->Busy[i], 0);
                return;
            }
        }
    }
    ExFreePoolWithTag(ptr, tag);
}

static void *DmsfzkLockCreate(void *context, dmsfz_lock_kind kind)
{
    UNREFERENCED_PARAMETER(context);
    UNREFERENCED_PARAMETER(kind);

    PERESOURCE resource = (PERESOURCE)ExAllocatePool2(POOL_FLAG_NON_PAGED, sizeof(ERESOURCE), DMSFZ_LOCK_TAG);
    if (resource == NULL) {
        return NULL;
    }
    if (!NT_SUCCESS(ExInitializeResourceLite(resource))) {
        ExFreePoolWithTag(resource, DMSFZ_LOCK_TAG);
        return NULL;
    }
    return resource;
}

static void DmsfzkLockDestroy(void *context, void *lock)
{
    UNREFERENCED_PARAMETER(context);
    (VOID)ExDeleteResourceLite((PERESOURCE)lock);
    ExFreePoolWithTag(lock, DMSFZ_LOCK_TAG);
}

/* An ERESOURCE must be acquired with normal kernel APCs disabled. */
static void DmsfzkAcquireShared(void *context, void *lock)
{
    UNREFERENCED_PARAMETER(context);
    KeEnterCriticalRegion();
    (VOID)ExAcquireResourceSharedLite((PERESOURCE)lock, TRUE);
}

static void DmsfzkAcquireExclusive(void *context, void *lock)
{
    UNREFERENCED_PARAMETER(context);
    KeEnterCriticalRegion();
    (VOID)ExAcquireResourceExclusiveLite((PERESOURCE)lock, TRUE);
}

static void DmsfzkRelease(void *context, void *lock)
{
    UNREFERENCED_PARAMETER(context);
    ExReleaseResourceLite((PERESOURCE)lock);
    KeLeaveCriticalRegion();
}

static uint64_t DmsfzkNowNs(void *context)
{
    UNREFERENCED_PARAMETER(context);
    /* Interrupt time counts 100-nanosecond units and never goes back. */
    return (uint64_t)KeQueryInterruptTime() * 100u;
}

VOID DmsfzKernelPlatformInit(_Out_ dmsfz_platform *platform, _In_opt_ PDMSFZ_SCRATCH_POOL scratchPool)
{
    RtlZeroMemory(platform, sizeof(*platform));
    platform->context = scratchPool;
    platform->alloc = DmsfzkAlloc;
    platform->free = DmsfzkFree;
    platform->lock_create = DmsfzkLockCreate;
    platform->lock_destroy = DmsfzkLockDestroy;
    platform->lock_acquire_shared = DmsfzkAcquireShared;
    platform->lock_release_shared = DmsfzkRelease;
    platform->lock_acquire_exclusive = DmsfzkAcquireExclusive;
    platform->lock_release_exclusive = DmsfzkRelease;
    platform->now_ns = DmsfzkNowNs;
}
