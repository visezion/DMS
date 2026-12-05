/*
 * User-mode shim of the few kernel APIs that the PORTABLE parts of the DMS Freeze driver use (the raw-extent medium in DmsFreezeFltIo.c and the
 * encrypting overlay backend in DmsFreezeFltCrypto.c). DmsFreezeFlt.h includes this file instead of ntddk.h when DMSFZ_HOST_TEST is defined.
 * Test code only: nothing here is compiled into the driver.
 */
#ifndef DMSFZ_KSHIM_H
#define DMSFZ_KSHIM_H

#define WIN32_LEAN_AND_MEAN
#define WIN32_NO_STATUS
#include <windows.h>
#include <winioctl.h>
#undef WIN32_NO_STATUS
#include <ntstatus.h>
#include <bcrypt.h>
#include <stdlib.h>
#include <string.h>

#ifndef NT_SUCCESS
#define NT_SUCCESS(status) (((NTSTATUS)(status)) >= 0)
#endif

typedef void *PDEVICE_OBJECT;

#ifndef MAXULONG
#define MAXULONG 0xffffffffUL
#endif
#define POOL_FLAG_NON_PAGED 0x40ull
#define IRP_MJ_READ 3
#define IRP_MJ_WRITE 4

static inline void *ExAllocatePool2(unsigned long long flags, size_t size, unsigned long tag)
{
    (void)flags;
    (void)tag;
    return calloc(1, size);   /* the kernel call returns zeroed memory too */
}

static inline void ExFreePoolWithTag(void *pointer, unsigned long tag)
{
    (void)tag;
    free(pointer);
}

typedef CRITICAL_SECTION FAST_MUTEX;
#define ExInitializeFastMutex(m) InitializeCriticalSection(m)
#define ExAcquireFastMutexUnsafe(m) EnterCriticalSection(m)
#define ExReleaseFastMutexUnsafe(m) LeaveCriticalSection(m)
#define KeEnterCriticalRegion() ((void)0)
#define KeLeaveCriticalRegion() ((void)0)

/* RtlCompareMemory lives in ntdll: a local equivalent keeps the test free of undocumented imports. */
static inline size_t DmsfzHostCompareMemory(const void *a, const void *b, size_t length)
{
    const unsigned char *x = (const unsigned char *)a;
    const unsigned char *y = (const unsigned char *)b;
    size_t i = 0;
    while (i < length && x[i] == y[i]) {
        i++;
    }
    return i;
}
#undef RtlCompareMemory
#define RtlCompareMemory(a, b, n) DmsfzHostCompareMemory((a), (b), (n))

#endif /* DMSFZ_KSHIM_H */
