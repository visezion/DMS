/*
 * Internal: atomic operations and bit scans on compiler intrinsics.
 *
 * Kernel builds use exactly these MSVC intrinsics (what InterlockedXxx expand
 * to), so no CRT or OS call is involved.  Loads are acquire, stores are
 * sequentially consistent, read-modify-write operations are full barriers.
 *
 * Supported: MSVC x64 (verified, including cl /kernel) and GCC/Clang through
 * the __atomic builtins (not exercised on this host).  Anything else is a
 * compile error on purpose; do not guess memory ordering for another target.
 */
#ifndef DMSFZ_ATOMIC_H
#define DMSFZ_ATOMIC_H

#include <stddef.h>
#include <stdint.h>

#if defined(_MSC_VER) && (defined(_M_X64) || defined(_M_AMD64))

#include <intrin.h>

/* x64 is total-store-order: an aligned load is already an acquire load once the
 * compiler is prevented from reordering around it. */
static inline uint32_t dmsfz_load32(const volatile uint32_t *p)
{
    uint32_t v = *p;
    _ReadWriteBarrier();
    return v;
}

static inline uint64_t dmsfz_load64(const volatile uint64_t *p)
{
    uint64_t v = *p;
    _ReadWriteBarrier();
    return v;
}

static inline void *dmsfz_load_ptr(void *const volatile *p)
{
    void *v = *p;
    _ReadWriteBarrier();
    return v;
}

static inline void dmsfz_store32(volatile uint32_t *p, uint32_t v)
{
    (void)_InterlockedExchange((volatile long *)p, (long)v);
}

static inline void dmsfz_store64(volatile uint64_t *p, uint64_t v)
{
    (void)_InterlockedExchange64((volatile long long *)p, (long long)v);
}

/* Returns the new value. */
static inline uint64_t dmsfz_add64(volatile uint64_t *p, uint64_t delta)
{
    return (uint64_t)_InterlockedExchangeAdd64((volatile long long *)p, (long long)delta) + delta;
}

/* Returns the value observed before the operation (== expected on success). */
static inline uint64_t dmsfz_cas64(volatile uint64_t *p, uint64_t expected, uint64_t desired)
{
    return (uint64_t)_InterlockedCompareExchange64((volatile long long *)p, (long long)desired,
                                                   (long long)expected);
}

static inline void *dmsfz_cas_ptr(void *volatile *p, void *expected, void *desired)
{
    return _InterlockedCompareExchangePointer(p, desired, expected);
}

/* v must be non-zero. */
static inline unsigned dmsfz_ctz64(uint64_t v)
{
    unsigned long index = 0;
    (void)_BitScanForward64(&index, v);
    return (unsigned)index;
}

/* floor(log2(v)); v must be non-zero. */
static inline unsigned dmsfz_log2_64(uint64_t v)
{
    unsigned long index = 0;
    (void)_BitScanReverse64(&index, v);
    return (unsigned)index;
}

#elif defined(__GNUC__) || defined(__clang__)

static inline uint32_t dmsfz_load32(const volatile uint32_t *p)
{
    return __atomic_load_n(p, __ATOMIC_ACQUIRE);
}

static inline uint64_t dmsfz_load64(const volatile uint64_t *p)
{
    return __atomic_load_n(p, __ATOMIC_ACQUIRE);
}

static inline void *dmsfz_load_ptr(void *const volatile *p)
{
    return __atomic_load_n(p, __ATOMIC_ACQUIRE);
}

static inline void dmsfz_store32(volatile uint32_t *p, uint32_t v)
{
    __atomic_store_n(p, v, __ATOMIC_SEQ_CST);
}

static inline void dmsfz_store64(volatile uint64_t *p, uint64_t v)
{
    __atomic_store_n(p, v, __ATOMIC_SEQ_CST);
}

static inline uint64_t dmsfz_add64(volatile uint64_t *p, uint64_t delta)
{
    return __atomic_add_fetch(p, delta, __ATOMIC_SEQ_CST);
}

static inline uint64_t dmsfz_cas64(volatile uint64_t *p, uint64_t expected, uint64_t desired)
{
    (void)__atomic_compare_exchange_n(p, &expected, desired, 0, __ATOMIC_SEQ_CST, __ATOMIC_SEQ_CST);
    return expected;
}

static inline void *dmsfz_cas_ptr(void *volatile *p, void *expected, void *desired)
{
    (void)__atomic_compare_exchange_n(p, &expected, desired, 0, __ATOMIC_SEQ_CST, __ATOMIC_SEQ_CST);
    return expected;
}

static inline unsigned dmsfz_ctz64(uint64_t v)
{
    return (unsigned)__builtin_ctzll(v);
}

static inline unsigned dmsfz_log2_64(uint64_t v)
{
    return 63u - (unsigned)__builtin_clzll(v);
}

#else
#error "dmsfz_atomic.h: unsupported compiler/architecture (MSVC x64 and GCC/Clang are supported)"
#endif

/* Raise *p to at least v. */
static inline void dmsfz_max64(volatile uint64_t *p, uint64_t v)
{
    uint64_t cur = dmsfz_load64(p);
    while (v > cur) {
        uint64_t prev = dmsfz_cas64(p, cur, v);
        if (prev == cur) {
            break;
        }
        cur = prev;
    }
}

#endif /* DMSFZ_ATOMIC_H */
